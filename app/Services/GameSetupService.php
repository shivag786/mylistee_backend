<?php

namespace App\Services;

use App\Models\Business;
use App\Models\GamePlay;
use App\Models\GamePrize;
use App\Models\GameRun;
use App\Models\Offer;
use App\Models\Product;
use App\Models\Reward;
use App\Models\Spin;
use App\Models\User;
use App\Services\WhatsApp\GameWonMessageService;
use App\Support\Always;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The shop's side of the games: start one with prizes, for how long, stop
 * it, and see who played and won. Playing itself is in GameService.
 */
class GameSetupService
{
    /** The wheel, listed with the games but run by SpinnerService. */
    public const SPIN = 'spin';

    private const WINNERS_PER_PAGE = 20;

    public function __construct(
        private readonly LoyaltyService $loyalty,
        private readonly GameWonMessageService $message,
        private readonly PrizeTerms $terms,
    ) {}

    /** The shop has the games (config/games.php). */
    public static function enabledFor(Business $business): bool
    {
        $shops = (array) config('games.shops', []);

        return in_array('*', $shops, true) || in_array($business->slug, $shops, true);
    }

    /**
     * The shop's page opens with the game zone. A shop named in the config always
     * does; every other shop only while there is something to play.
     */
    public static function zoneOpenFor(Business $business, bool $playable): bool
    {
        return self::enabledFor($business)
            && ($playable || in_array($business->slug, (array) config('games.shops', []), true));
    }

    /** @return list<string> every game's key, the wheel first */
    public static function keys(): array
    {
        return [self::SPIN, ...array_keys((array) config('games.levels'))];
    }

    /**
     * The four boxes on the shop's dashboard.
     *
     * @return list<array<string, mixed>>
     */
    public function overview(Business $business): array
    {
        return array_map(fn (string $game) => $this->box($business, $game), self::keys());
    }

    /**
     * One game's page: its state, how to set it up, and who won.
     *
     * @return array<string, mixed>
     */
    public function page(Business $business, string $game, int $page = 1, bool $sizes = false): array
    {
        $winners = $this->won($business, $game)->with('customer:id,name')->latest('won_at')->latest('id')
            ->paginate(self::WINNERS_PER_PAGE, ['*'], 'page', max(1, $page));

        return $this->box($business, $game) + [
            'choices' => [
                'hours' => array_values((array) config('games.hours')),
                'show' => array_values((array) config('games.show')),
                'maxPrizes' => (int) config('games.max_prizes'),
                'comboItems' => (array) config('games.combo_items'),
                'maxDays' => (int) config('games.max_days'),
                // Layers on the way that can have a prize of their own, even after losing.
                'layers' => array_keys((array) config("games.levels.{$game}.safe", [])),
                'prizeHours' => (int) config('games.prize_hours'),
                // Till when a prize won right now works.
                'prizeUntil' => $this->terms->until($business, now((string) config('app.business_timezone'))->addHours((int) config('games.prize_hours')))->toIso8601String(),
            ],
            'menu' => $game === self::SPIN ? [] : $this->menu($business, $sizes),
            // The last run's prizes, to start again with.
            'last' => $game === self::SPIN ? null : $this->lastRun($business, $game),
            'message' => $game === self::SPIN ? null : $this->message->state($business),
            'winners' => collect($winners->items())->map(fn (Reward $r) => [
                'id' => $r->uuid,
                // The name only: a customer's number is theirs to give.
                'name' => $r->customer?->name ?: 'Customer',
                'prize' => $r->title,
                'status' => $r->isExpired() && $r->status->value === 'active' ? 'expired' : $r->status->value,
                'wonAt' => $r->won_at?->toIso8601String(),
                'usedAt' => $r->redeemed_at?->toIso8601String(),
                'expiresAt' => $r->expires_at?->toIso8601String(),
            ])->all(),
            'page' => ['current' => $winners->currentPage(), 'last' => $winners->lastPage(), 'total' => $winners->total()],
        ];
    }

    /**
     * Start a game: every day until the shop stops it, or for a set time.
     *
     * @param  array{always?: bool, hours?: int|null, startsAt?: string|null, endsAt?: string|null, show: int, message?: bool, prizes: list<array<string, mixed>>}  $data  validated input
     *
     * @throws ValidationException
     */
    public function start(Business $business, string $game, array $data, User $actor): GameRun
    {
        ksort($data['prizes']); // validation gives them back by which fields they have
        $prizes = array_map(fn (int $i) => $this->prize($business, $data['prizes'][$i], "prizes.{$i}"), array_keys($data['prizes']));
        $same = array_map(fn (array $p) => json_encode([$p['at_layer'], $p['name'], $p['daily_from'], $p['daily_to']]), $prizes);
        if (count($prizes) !== count(array_unique($same))) {
            throw ValidationException::withMessages(['prizes' => ['The same prize is there twice.']]);
        }
        $boxes = array_count_values(array_map(fn (array $p) => (int) $p['at_layer'], $prizes));
        if (max($boxes) > (int) config('games.max_prizes')) {
            throw ValidationException::withMessages(['prizes' => ['Up to '.config('games.max_prizes').' prizes fit on one layer.']]);
        }
        // Only the layers on the way have prizes: there is nothing to choose from.
        $big = $boxes[0] ?? 0;
        if ($big > 0 && $big < (int) $data['show']) {
            throw ValidationException::withMessages(['show' => ['Add at least '.$data['show'].' prizes to show a winner '.$data['show'].'.']]);
        }

        $zone = (string) config('app.timezone');
        $starts = isset($data['startsAt']) ? Carbon::parse($data['startsAt'])->setTimezone($zone)->max(now()) : now();
        $always = (bool) ($data['always'] ?? false);
        $ends = $always ? Carbon::parse(Always::DAY)->endOfDay() : (isset($data['endsAt']) ? Carbon::parse($data['endsAt'])->setTimezone($zone) : $starts->copy()->addHours((int) $data['hours']));
        if (! $always && $ends->gt($starts->copy()->addDays((int) config('games.max_days')))) {
            throw ValidationException::withMessages(['endsAt' => ['A game can run for up to '.config('games.max_days').' days.']]);
        }

        return DB::transaction(function () use ($business, $game, $data, $prizes, $big, $always, $starts, $ends, $actor): GameRun {
            // One at a time for a shop: two taps must not start two runs.
            Business::query()->whereKey($business->id)->lockForUpdate()->first();
            if ($this->liveRun($business, $game) !== null) {
                throw ValidationException::withMessages(['game' => ['This game is already running. Stop it first to change the prizes.']]);
            }
            $run = GameRun::create([
                'business_id' => $business->id,
                'game' => $game,
                'hours' => $always ? 0 : (int) ceil($starts->diffInHours($ends)),
                'show_prizes' => $big > 0 ? (int) $data['show'] : 1,
                'message_winners' => (bool) ($data['message'] ?? false),
                'starts_at' => $starts,
                'ends_at' => $ends,
                'created_by' => $actor->id,
            ]);
            $run->prizes()->createMany($prizes);

            return $run;
        });
    }

    /** What runs now loses its end: it stays, day after day, until the shop stops it. */
    public function keepOn(Business $business, string $game): void
    {
        if ($game !== self::SPIN) {
            $this->liveRun($business, $game)?->update(['ends_at' => Carbon::parse(Always::DAY)->endOfDay(), 'hours' => 0]);

            return;
        }
        $business->offers()->live()->get()->each(fn (Offer $o) => $o->update(['ends_at' => Always::DAY, 'live_until' => null]));
    }

    /** The day of the week on which the wheel and the games rest; null = none. */
    public function setOffDay(Business $business, ?int $day): void
    {
        $business->forceFill(['play_off_day' => $day])->save();
    }

    /**
     * When customers can play here, the same for the wheel and every game: the shop's hours, without its day off.
     *
     * @return array{hours: array{from: string|null, to: string|null}|null, offDay: int|null, openNow: bool, opensAt: string|null, closesAt: string|null}
     */
    public static function times(Business $business): array
    {
        $opens = $business->playsFrom(now());
        $open = ! $opens->isFuture();

        return [
            'hours' => $business->hasHours() ? ['from' => Offer::hourLabel((string) $business->opening_time), 'to' => Offer::hourLabel((string) $business->closing_time)] : null,
            'offDay' => $business->play_off_day,
            'openNow' => $open,
            'opensAt' => $open ? null : $opens->toIso8601String(),
            'closesAt' => $open ? $business->playsUntil()?->toIso8601String() : null,
        ];
    }

    /** Stop a game now, also one that waits for its start. Prizes already won stay in the customers' wallets. */
    public function stop(Business $business, string $game): void
    {
        $this->liveRun($business, $game)?->update(['ends_at' => now()]);
    }

    /** The run that is on, or set for later. */
    public function liveRun(Business $business, string $game): ?GameRun
    {
        return GameRun::query()->where('business_id', $business->id)->where('game', $game)->current()->with('prizes')->latest('id')->first();
    }

    /** @return array<string, mixed> */
    private function box(Business $business, string $game): array
    {
        $won = $this->won($business, $game);
        $counts = [
            'players' => $this->players($business, $game),
            'people' => (clone $won)->distinct()->count('customer_id'),
            'won' => (clone $won)->count(),
            'used' => (clone $won)->whereNotNull('redeemed_at')->count(),
            'times' => self::times($business),
        ];

        if ($game === self::SPIN) {
            $live = $business->offers()->live()->count();

            return ['game' => $game, 'name' => 'Spin & Win', 'level' => null, 'goal' => null, 'safe' => [],
                'running' => $live >= SpinnerService::MIN_PRIZES, 'run' => null, 'prizeCount' => $live,
                'endsAt' => $this->terms->wheelEnds($business)?->toIso8601String()] + $counts;
        }

        $level = (array) config("games.levels.{$game}");
        $run = $this->liveRun($business, $game);

        return [
            'game' => $game,
            'name' => $level['name'],
            'level' => (int) array_search($game, array_keys((array) config('games.levels')), true) + 1,
            'goal' => (int) $level['goal'],
            'safe' => $this->loyalty->isEnabled($business)
                ? array_map(fn (int $at) => ['at' => $at, 'coins' => (int) $level['safe'][$at]], array_keys($level['safe']))
                : [],
            // A run that waits for its start is there, but not running yet.
            'running' => $run !== null && ! $run->starts_at->isFuture(),
            'run' => $run === null ? null : $this->runPayload($run),
            'prizeCount' => $run?->prizes->count() ?? 0,
            // Null for one that runs until it is stopped.
            'endsAt' => Always::end($run?->ends_at)?->toIso8601String(),
        ] + $counts;
    }

    /** @return array<string, mixed> */
    private function runPayload(GameRun $run): array
    {
        $all = $run->prizes;
        $won = Reward::query()->whereIn('game_prize_id', $all->pluck('id'))
            ->selectRaw('game_prize_id, COUNT(*) as n, COUNT(redeemed_at) as used')->groupBy('game_prize_id')->get()->keyBy('game_prize_id');
        $products = Product::query()->whereIn('id', $all->flatMap(fn (GamePrize $p) => array_column($p->items, 'product_id')))->pluck('uuid', 'id');

        $prize = fn (GamePrize $p): array => [
            'id' => $p->uuid,
            'kind' => $p->kind,
            'name' => $p->name,
            'normalPrice' => $p->normal_price,
            'price' => $p->price,
            // Won from this many layers on, even after losing; null = by finishing.
            'at' => $p->at_layer,
            'from' => GamePrize::hourLabel($p->daily_from),
            'to' => GamePrize::hourLabel($p->daily_to),
            'perDay' => $p->perDay(),
            'leftToday' => $p->leftToday(),
            'items' => array_values(array_filter(array_map(fn (array $i) => isset($products[$i['product_id']])
                ? ['productId' => $products[$i['product_id']], 'variant' => $i['variant_id'] ?? null, 'quantity' => (int) $i['quantity']] : null, $p->items))),
            'won' => (int) ($won[$p->id]->n ?? 0),
            'used' => (int) ($won[$p->id]->used ?? 0),
        ];

        return [
            'id' => $run->uuid,
            'hours' => $run->hours,
            'show' => $run->show_prizes,
            'message' => $run->message_winners,
            'startsAt' => $run->starts_at->toIso8601String(),
            'endsAt' => Always::end($run->ends_at)?->toIso8601String(),
            'prizes' => $all->map($prize)->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function lastRun(Business $business, string $game): ?array
    {
        $run = GameRun::query()->where('business_id', $business->id)->where('game', $game)->with('prizes')->latest('id')->first();

        return $run === null ? null : $this->runPayload($run);
    }

    /** What was won in a game at this shop. @return Builder<Reward> */
    private function won(Business $business, string $game): Builder
    {
        return Reward::query()->where('business_id', $business->id)->wonIn($game);
    }

    /** Different signed-in customers for the wheel; every finished play for a game (most play as guests). */
    private function players(Business $business, string $game): int
    {
        return $game === self::SPIN
            ? Spin::query()->where('business_id', $business->id)->distinct()->count('customer_id')
            : GamePlay::query()->where('business_id', $business->id)->where('game', $game)->whereNotNull('finished_at')->count();
    }

    /**
     * The dishes a prize can be made of, at today's price. With $sizes every
     * size is a line of its own; older apps get each dish once, in its
     * cheapest size.
     *
     * @return list<array<string, mixed>>
     */
    private function menu(Business $business, bool $sizes): array
    {
        return $business->products()->with(['promotions', 'category'])->where('is_visible', true)->where('in_stock', true)
            ->orderBy('position')->latest('id')->get()
            ->flatMap(function (Product $p) use ($sizes): array {
                $variants = $sizes ? $p->variants() : [];
                [$name, $price] = $p->menuPrice();
                $line = fn (?array $variant): array => [
                    'productId' => $p->uuid,
                    'variant' => $variant['id'] ?? null,
                    'size' => $variant !== null ? Product::variantLabel($variant) : null,
                    'name' => $variant !== null ? $p->name : $name,
                    'category' => $p->category?->name,
                    'imageUrl' => $p->image_path ? Storage::disk('public')->url($p->image_path) : null,
                    'mrp' => $p->mrp !== null && $p->variants() === [] && (float) $p->mrp > $price ? (float) $p->mrp : null,
                    'price' => $variant !== null ? $p->priceFor($variant['id']) : $price,
                ];

                return $variants === [] ? [$line(null)] : array_map($line, $variants);
            })->filter(fn (array $d) => $d['price'] > 1)->values()->all();
    }

    /**
     * One prize checked against the menu: its price can only go down.
     *
     * @param  array{kind: string, price: float|int|string, at?: int|null, from?: string|null, to?: string|null, perDay?: int|null, items: list<array{productId: string, variant?: string|null, quantity?: int}>}  $input
     * @return array{kind: string, items: list<array<string, mixed>>, name: string, normal_price: float, price: float, at_layer: int|null, daily_from: string|null, daily_to: string|null, daily_limit: int|null}
     */
    private function prize(Business $business, array $input, string $field): array
    {
        $fail = fn (string $why) => throw ValidationException::withMessages([$field => [$why]]);
        $limits = (array) config('games.combo_items');
        $count = count($input['items']);
        if ($input['kind'] === GamePrize::PRODUCT ? $count !== 1 : ($count < $limits['min'] || $count > $limits['max'])) {
            $fail($input['kind'] === GamePrize::PRODUCT ? 'Choose one dish.' : "A combo needs {$limits['min']} to {$limits['max']} dishes.");
        }

        $picks = array_map(fn (array $i) => $i['productId'].'|'.($i['variant'] ?? ''), $input['items']);
        if (count(array_unique($picks)) !== $count) {
            $fail('The same dish is there twice. Raise its quantity instead.');
        }

        /** @var Collection<string, Product> $products */
        $products = $business->products()->with('promotions')->whereIn('uuid', array_column($input['items'], 'productId'))->get()->keyBy('uuid');
        $normal = 0.0;
        $items = [];
        foreach ($input['items'] as $item) {
            $product = $products[$item['productId']] ?? null;
            if ($product === null || ! $product->is_visible) {
                $fail('One of the dishes is not in your menu.');
            }
            $quantity = $input['kind'] === GamePrize::PRODUCT ? 1 : max(1, (int) ($item['quantity'] ?? 1));
            $variantId = $item['variant'] ?? null;
            if ($variantId === null) {
                [$label, $price] = $product->menuPrice();
            } else {
                $variant = collect($product->variants())->firstWhere('id', $variantId);
                if ($variant === null) {
                    $fail("{$product->name}: this size is no longer on your menu.");
                }
                [$label, $price] = [$product->name.' ('.Product::variantLabel($variant).')', $product->priceFor($variantId)];
            }
            $normal += $price * $quantity;
            $items[] = ['product_id' => $product->id, 'variant_id' => $variantId, 'name' => $label, 'quantity' => $quantity];
        }

        $normal = round($normal, 2);
        $price = round((float) $input['price'], 2);
        if ($price >= $normal) {
            $fail('The prize price must be less than '.OwnerAlertService::money($normal).', what customers pay now.');
        }

        return [
            'kind' => $input['kind'],
            'items' => $items,
            'name' => Str::limit(implode(' + ', array_map(fn (array $i) => ($i['quantity'] > 1 ? $i['quantity'].'× ' : '').$i['name'], $items)), 180),
            'normal_price' => $normal,
            'price' => $price,
            'at_layer' => isset($input['at']) ? (int) $input['at'] : null,
            'daily_from' => $input['from'] ?? null,
            'daily_to' => $input['to'] ?? null,
            'daily_limit' => isset($input['perDay']) ? (int) $input['perDay'] : null,
        ];
    }
}
