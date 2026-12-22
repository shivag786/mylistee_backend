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
use Illuminate\Support\Carbon;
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
    public function __construct(
        private readonly PromotionService $promotions,
        private readonly OfferService $offers,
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
            ->with('product:id,name')->latest('id')->get();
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
                    'item' => $p->product?->name,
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
                'prizes' => $prizes->map(fn (Offer $o) => [
                    'id' => $o->uuid,
                    'title' => $o->title,
                    'endsAt' => $o->ends_at?->toDateString(),
                    'wins' => (int) ($wins[$o->id] ?? 0),
                ])->all(),
                'spins' => (clone $spins)->count(),
                'spinsToday' => (clone $spins)->whereDate('created_at', Carbon::today())->count(),
                'players' => (clone $spins)->distinct()->count('customer_id'),
            ],
        ];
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
     * @param  \Illuminate\Database\Eloquent\Builder<T>  $query
     * @return T
     */
    private function owned($query, Business $business, string $uuid)
    {
        $row = $query->where('business_id', $business->id)->where('uuid', $uuid)->first();
        abort_if($row === null, 404, 'Not found.');

        return $row;
    }
}
