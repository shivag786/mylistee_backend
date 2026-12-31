<?php

namespace App\Services;

use App\Enums\OfferStatus;
use App\Enums\PromotionStatus;
use App\Models\Business;
use App\Models\Combo;
use App\Models\Coupon;
use App\Models\Offer;
use App\Models\OrderItem;
use App\Models\Promotion;
use App\Models\User;
use App\Support\Always;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The owner's Grow page: what is running now (combos, menu offers, coupon
 * codes, spin prizes), how many people used each one, and a one-tap stop.
 *
 * Creating things stays with the existing services (AI advisor approve,
 * ComboService, PromotionService, OfferService); this only reads and stops.
 */
class GrowService
{
    /** "The same prizes again" is offered for this many days after they ended. */
    public const AGAIN_DAYS = 7;

    public function __construct(
        private readonly PromotionService $promotions,
        private readonly OfferService $offers,
        private readonly PrizeTerms $terms,
        private readonly SpinnerService $spinner,
    ) {}

    /** @return array<string, mixed> */
    public function summary(Business $business): array
    {
        $now = Carbon::now();
        $counted = (array) config('ai_advisor.counted_statuses', ['paid', 'completed']);

        // ---- combos: visible and inside their dates
        $combos = Combo::query()->where('business_id', $business->id)->where('is_visible', true)->latest('id')->get()
            ->filter(fn (Combo $c) => $c->isActiveNow($now))->values();
        $comboUse = $this->lineUse('combo_id', $combos->pluck('id')->all(), $counted);

        // ---- menu offers (promotions) still to run or running
        $promos = Promotion::query()->where('business_id', $business->id)
            ->whereIn('status', [PromotionStatus::Running->value, PromotionStatus::Scheduled->value])
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->with('product:id,name,options')->latest('id')->get();
        $promoUse = $this->lineUse('promotion_id', $promos->pluck('id')->all(), $counted);

        // ---- shop-wide coupon codes (not one customer's reward coupon)
        $coupons = Coupon::query()->where('business_id', $business->id)->whereNull('customer_id')
            ->where('kind', Coupon::KIND_CODE)->where('active', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->latest('id')->get();

        // ---- spin prizes
        $prizes = $business->offers()->live()->latest('id')->get();
        $wins = DB::table('spins')->where('business_id', $business->id)->whereIn('offer_id', $prizes->pluck('id'))
            ->selectRaw('offer_id, COUNT(*) as n')->groupBy('offer_id')->pluck('n', 'offer_id');
        $spins = DB::table('spins')->where('business_id', $business->id);
        $upcoming = $business->offers()->where('status', OfferStatus::Active->value)
            ->where(fn ($q) => $q->whereDate('starts_at', '>', SpinnerService::today()->toDateString())->orWhere('live_from', '>', $now))
            ->orderBy('starts_at')->orderBy('live_from')->get();
        $wheel = $this->spinner->wheel($business);
        $terms = fn (Offer $o): array => [
            // Its exact last moment, its hours of the day and how many a day.
            // Null: every day until the shop stops it.
            'until' => Always::end($o->endMoment())?->toIso8601String(),
            'from' => Offer::hourLabel($o->daily_from),
            'to' => Offer::hourLabel($o->daily_to),
            'perDay' => $o->perDay(),
        ];

        return [
            'combos' => $combos->map(fn (Combo $c) => [
                'id' => $c->uuid,
                'name' => $c->name,
                'price' => (float) $c->combo_price,
                'endsAt' => $c->auto_disable ? $c->ends_at?->toIso8601String() : null,
                'orders' => (int) ($comboUse[$c->id]->orders ?? 0),
                'sold' => (int) ($comboUse[$c->id]->qty ?? 0),
                'revenue' => round((float) ($comboUse[$c->id]->revenue ?? 0), 2),
            ])->all(),
            'offers' => [
                ...$promos->map(fn (Promotion $p) => [
                    'kind' => 'promotion',
                    'id' => $p->uuid,
                    'name' => $p->name,
                    'item' => $p->product === null ? null
                        : $p->product->name.(($sizes = $p->product->offerSizes($p)) !== [] ? ' ('.implode(', ', $sizes).')' : ''),
                    'live' => $p->isActiveNow($now),
                    'endsAt' => $p->ends_at?->toIso8601String(),
                    'orders' => (int) ($promoUse[$p->id]->orders ?? 0),
                    'sold' => (int) ($promoUse[$p->id]->qty ?? 0),
                ])->all(),
                ...$coupons->map(fn (Coupon $c) => [
                    'kind' => 'coupon',
                    'id' => $c->uuid,
                    'name' => $c->title ?: $c->code,
                    'item' => 'Code '.$c->code,
                    'live' => $c->isLive($now),
                    'endsAt' => $c->expires_at?->toIso8601String(),
                    'orders' => (int) $c->used_count,
                    'sold' => (int) $c->used_count,
                ])->all(),
            ],
            'spin' => [
                'minPrizes' => SpinnerService::MIN_PRIZES,
                'running' => $prizes->count() >= SpinnerService::MIN_PRIZES,
                // It turns only while the shop is open: whether it can be turned now, and when next.
                'openNow' => $wheel['open'],
                'opensAt' => $wheel['opensAt']?->toIso8601String(),
                'hours' => $business->hasHours() ? ['from' => Offer::hourLabel((string) $business->opening_time), 'to' => Offer::hourLabel((string) $business->closing_time)] : null,
                // The hours and the day off, as for the games.
                'times' => GameSetupService::times($business),
                // "Better luck next time" on the wheel: off, or how often.
                'betterLuck' => $business->spin_better_luck ?? 'off',
                'betterLuckChoices' => ['off', ...array_keys((array) config('spin.better_luck'))],
                // When the wheel stops, and till when a prize won right now works.
                'endsAt' => $this->terms->wheelEnds($business)?->toIso8601String(),
                'prizeUntil' => $this->terms->spinUntil($business)->toIso8601String(),
                'prizes' => $prizes->map(fn (Offer $o) => [
                    'id' => $o->uuid,
                    'title' => $o->title,
                    'endsAt' => Always::end($o->ends_at)?->toDateString(),
                    'wins' => (int) ($wins[$o->id] ?? 0),
                    'leftToday' => $o->leftToday(),
                ] + $terms($o))->all(),
                // Prizes set for a coming day.
                'upcoming' => $upcoming->map(fn (Offer $o) => [
                    'id' => $o->uuid,
                    'title' => $o->title,
                    'startsAt' => $o->starts_at->toDateString(),
                    'endsAt' => Always::end($o->ends_at)?->toDateString(),
                    'begins' => ($o->live_from ?? Carbon::parse($o->starts_at->toDateString(), (string) config('app.business_timezone', 'Asia/Kolkata')))->toIso8601String(),
                ] + $terms($o))->all(),
                // The last day's prizes not on the wheel now: one tap puts them back.
                'again' => $this->lastPrizes($business)->pluck('title')->all(),
                'spins' => (clone $spins)->count(),
                'spinsToday' => (clone $spins)->where('created_at', '>=', SpinnerService::startOfToday())->count(),
                'players' => (clone $spins)->distinct()->count('customer_id'),
            ],
        ];
    }

    /**
     * Prizes of the last day the wheel had any, without those running now.
     *
     * @return Collection<int, Offer>
     */
    public function lastPrizes(Business $business): Collection
    {
        $today = SpinnerService::today();
        $ended = $business->offers()->where('status', OfferStatus::Active->value)
            ->where(fn ($q) => $q->whereDate('ends_at', '<', $today->toDateString())->orWhere('live_until', '<=', now()))
            ->whereDate('ends_at', '>=', $today->copy()->subDays(self::AGAIN_DAYS)->toDateString())
            ->latest('ends_at')->latest('id')->get();
        $day = $ended->first()?->ends_at->toDateString();
        $running = $business->offers()->live()->pluck('title')->map(fn (string $t) => mb_strtolower($t))->all();

        return $ended->filter(fn (Offer $o) => $o->ends_at->toDateString() === $day)
            ->unique(fn (Offer $o) => mb_strtolower($o->title))
            ->reject(fn (Offer $o) => in_array(mb_strtolower($o->title), $running, true))
            ->values();
    }

    /** Put the last day's prizes on the wheel again, every day until the shop stops them. Returns how many. */
    public function spinAgain(Business $business, User $actor): int
    {
        $last = $this->lastPrizes($business);
        if ($last->isEmpty()) {
            throw ValidationException::withMessages(['prizes' => ['There are no old prizes to bring back. Add new ones.']]);
        }
        $today = SpinnerService::today()->toDateString();

        DB::transaction(fn () => $last->each(fn (Offer $o) => $this->offers->create($business, [
            ...$o->only(['title', 'description', 'reward_value', 'daily_from', 'daily_to', 'daily_limit', 'total_quantity', 'weight', 'priority', 'premium_only', 'visibility']),
            'type' => $o->type->value,
            'starts_at' => $today,
            'ends_at' => Always::DAY,
        ], author: $actor)));

        return $last->count();
    }

    /** How often the wheel may stop on "better luck next time"; 'off' = never. */
    public function setBetterLuck(Business $business, string $level): void
    {
        $business->forceFill(['spin_better_luck' => $level === 'off' ? null : $level])->save();
    }

    /** Stop one running thing. `$type`: combo | promotion | coupon | prize. */
    public function stop(Business $business, string $type, string $uuid): void
    {
        match ($type) {
            'combo' => $this->owned(Combo::query(), $business, $uuid)->update(['is_visible' => false]),
            'promotion' => $this->promotions->pause($this->owned(Promotion::query(), $business, $uuid)),
            'coupon' => $this->owned(Coupon::query()->whereNull('customer_id'), $business, $uuid)->update(['active' => false]),
            'prize' => $this->offers->setStatus($this->owned(Offer::query(), $business, $uuid), OfferStatus::Archived),
            default => throw ValidationException::withMessages(['type' => ['Unknown item.']]),
        };
    }

    /**
     * Orders, quantity and money per combo / promotion from counted orders.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $statuses
     * @return array<int, object>
     */
    private function lineUse(string $column, array $ids, array $statuses): array
    {
        if ($ids === []) {
            return [];
        }

        return OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn("order_items.{$column}", $ids)->whereIn('orders.status', $statuses)
            ->selectRaw("order_items.{$column} as k, COUNT(DISTINCT order_items.order_id) as orders, SUM(order_items.quantity) as qty, SUM(order_items.quantity * order_items.unit_price) as revenue")
            ->groupBy("order_items.{$column}")->get()->keyBy('k')->all();
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @return T
     */
    private function owned($query, Business $business, string $uuid)
    {
        $row = $query->where('business_id', $business->id)->where('uuid', $uuid)->first();
        abort_if($row === null, 404, 'Not found.');

        return $row;
    }
}
