<?php

namespace App\Services;

use App\Models\Business;
use App\Models\GamePlay;
use App\Models\GamePrize;
use App\Models\GameRun;
use App\Models\Product;
use App\Models\Reward;
use App\Models\Spin;
use App\Models\User;
use App\Services\WhatsApp\GameWonMessageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The shop's side of the games: start one with prizes for 24 or 48 hours, stop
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
    public function page(Business $business, string $game, int $page = 1): array
    {
        $winners = $this->won($business, $game)->with('customer:id,name')->latest('won_at')->latest('id')
            ->paginate(self::WINNERS_PER_PAGE, ['*'], 'page', max(1, $page));

        return $this->box($business, $game) + [
            'choices' => [
                'hours' => array_values((array) config('games.hours')),
                'show' => array_values((array) config('games.show')),
                'maxPrizes' => (int) config('games.max_prizes'),
                'comboItems' => (array) config('games.combo_items'),
                // Layers after which the shop's small prize is sure; null where the game has none.
                'safePrizeAt' => config("games.levels.{$game}.safe_prize_at"),
                'prizeHours' => (int) config('games.prize_hours'),
                // Till when a prize won right now works.
                'prizeUntil' => $this->terms->until($business, now((string) config('app.business_timezone'))->addHours((int) config('games.prize_hours')))->toIso8601String(),
            ],
            'menu' => $game === self::SPIN ? [] : $this->menu($business),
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
     * Start a game.
     *
     * @param  array{hours: int, show: int, message?: bool, prizes: list<array{kind: string, price: float|int|string, items: list<array{productId: string, quantity?: int}>}>, safePrize?: array{kind: string, price: float|int|string, items: list<array{productId: string, quantity?: int}>}|null}  $data  validated input
     *
     * @throws ValidationException
     */
    public function start(Business $business, string $game, array $data, User $actor): GameRun
    {
        $prizes = array_map(fn (int $i) => $this->prize($business, $data['prizes'][$i], "prizes.{$i}"), array_keys($data['prizes']));
        if (count($prizes) !== count(array_unique(array_column($prizes, 'name')))) {
            throw ValidationException::withMessages(['prizes' => ['The same prize is there twice.']]);
        }
        if (count($prizes) < (int) $data['show']) {
            throw ValidationException::withMessages(['show' => ['Add at least '.$data['show'].' prizes to show a winner '.$data['show'].'.']]);
        }

        $safe = isset($data['safePrize'])
            ? $this->prize($business, $data['safePrize'], 'safePrize') + ['at_layer' => (int) config("games.levels.{$game}.safe_prize_at")]
            : null;

        return DB::transaction(function () use ($business, $game, $data, $prizes, $safe, $actor): GameRun {
            // One at a time for a shop: two taps must not start two runs.
            Business::query()->whereKey($business->id)->lockForUpdate()->first();
            if ($this->liveRun($business, $game) !== null) {
                throw ValidationException::withMessages(['game' => ['This game is already running. Stop it first to change the prizes.']]);
            }
            $run = GameRun::create([
                'business_id' => $business->id,
                'game' => $game,
                'hours' => (int) $data['hours'],
                'show_prizes' => (int) $data['show'],
                'message_winners' => (bool) ($data['message'] ?? false),
                'starts_at' => now(),
                'ends_at' => now()->addHours((int) $data['hours']),
                'created_by' => $actor->id,
            ]);
            $run->prizes()->createMany($prizes);
            if ($safe !== null) {
                $run->safePrize()->create($safe);
            }

            return $run;
        });
    }

    /** Stop a game now. Prizes already won stay in the customers' wallets. */
    public function stop(Business $business, string $game): void
    {
        $this->liveRun($business, $game)?->update(['ends_at' => now()]);
    }

    public function liveRun(Business $business, string $game): ?GameRun
    {
        return GameRun::query()->where('business_id', $business->id)->where('game', $game)->live()->with(['prizes', 'safePrize'])->latest('id')->first();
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
            'running' => $run !== null,
            'run' => $run === null ? null : $this->runPayload($run),
            'prizeCount' => $run?->prizes->count() ?? 0,
            'endsAt' => $run?->ends_at->toIso8601String(),
        ] + $counts;
    }

    /** @return array<string, mixed> */
    private function runPayload(GameRun $run): array
    {
        $all = $run->prizes->concat($run->safePrize === null ? [] : [$run->safePrize]);
        $won = Reward::query()->whereIn('game_prize_id', $all->pluck('id'))
            ->selectRaw('game_prize_id, COUNT(*) as n, COUNT(redeemed_at) as used')->groupBy('game_prize_id')->get()->keyBy('game_prize_id');
        $products = Product::query()->whereIn('id', $all->flatMap(fn (GamePrize $p) => array_column($p->items, 'product_id')))->pluck('uuid', 'id');

        $prize = fn (GamePrize $p): array => [
            'id' => $p->uuid,
            'kind' => $p->kind,
            'name' => $p->name,
            'normalPrice' => $p->normal_price,
            'price' => $p->price,
            'items' => array_values(array_filter(array_map(fn (array $i) => isset($products[$i['product_id']])
                ? ['productId' => $products[$i['product_id']], 'quantity' => (int) $i['quantity']] : null, $p->items))),
            'won' => (int) ($won[$p->id]->n ?? 0),
            'used' => (int) ($won[$p->id]->used ?? 0),
        ];

        return [
            'id' => $run->uuid,
            'hours' => $run->hours,
            'show' => $run->show_prizes,
            'message' => $run->message_winners,
            'endsAt' => $run->ends_at->toIso8601String(),
            'prizes' => $run->prizes->map($prize)->all(),
            // Won from `at` layers on, even after losing.
            'safePrize' => $run->safePrize === null ? null : $prize($run->safePrize) + ['at' => $run->safePrize->at_layer],
        ];
    }

    /** @return array<string, mixed>|null */
    private function lastRun(Business $business, string $game): ?array
    {
        $run = GameRun::query()->where('business_id', $business->id)->where('game', $game)->with(['prizes', 'safePrize'])->latest('id')->first();

        return $run === null ? null : $this->runPayload($run);
    }

    /** What was won in a game at this shop. @return Builder<Reward> */
    private function won(Business $business, string $game): Builder
    {
        return Reward::query()->where('business_id', $business->id)->when(
            $game === self::SPIN,
            fn (Builder $q) => $q->whereNotNull('offer_id'),
            fn (Builder $q) => $q->whereIn('game_prize_id', GamePrize::query()->select('id')
                ->whereIn('game_run_id', GameRun::query()->select('id')->where('business_id', $business->id)->where('game', $game))),
        );
    }

    /** Different signed-in customers for the wheel; every finished play for a game (most play as guests). */
    private function players(Business $business, string $game): int
    {
        return $game === self::SPIN
            ? Spin::query()->where('business_id', $business->id)->distinct()->count('customer_id')
            : GamePlay::query()->where('business_id', $business->id)->where('game', $game)->whereNotNull('finished_at')->count();
    }

    /**
     * The dishes a prize can be made of, at today's price.
     *
     * @return list<array<string, mixed>>
     */
    private function menu(Business $business): array
    {
        return $business->products()->with(['promotions', 'category'])->where('is_visible', true)->where('in_stock', true)
            ->orderBy('position')->latest('id')->get()
            ->map(function (Product $p): array {
                [$name, $price] = $p->menuPrice();

                return [
                    'productId' => $p->uuid,
                    'name' => $name,
                    'category' => $p->category?->name,
                    'imageUrl' => $p->image_path ? Storage::disk('public')->url($p->image_path) : null,
                    'mrp' => $p->mrp !== null && $p->variants() === [] && (float) $p->mrp > $price ? (float) $p->mrp : null,
                    'price' => $price,
                ];
            })->filter(fn (array $d) => $d['price'] > 1)->values()->all();
    }

    /**
     * One prize checked against the menu: its price can only go down.
     *
     * @param  array{kind: string, price: float|int|string, items: list<array{productId: string, quantity?: int}>}  $input
     * @return array{kind: string, items: list<array<string, mixed>>, name: string, normal_price: float, price: float}
     */
    private function prize(Business $business, array $input, string $field): array
    {
        $fail = fn (string $why) => throw ValidationException::withMessages([$field => [$why]]);
        $limits = (array) config('games.combo_items');
        $count = count($input['items']);
        if ($input['kind'] === GamePrize::PRODUCT ? $count !== 1 : ($count < $limits['min'] || $count > $limits['max'])) {
            $fail($input['kind'] === GamePrize::PRODUCT ? 'Choose one dish.' : "A combo needs {$limits['min']} to {$limits['max']} dishes.");
        }

        if (count(array_unique(array_column($input['items'], 'productId'))) !== $count) {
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
            [$label, $price] = $product->menuPrice();
            $normal += $price * $quantity;
            $items[] = ['product_id' => $product->id, 'name' => $label, 'quantity' => $quantity];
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
        ];
    }
}
