<?php

namespace App\Services;

use App\Enums\BusinessStatus;
use App\Enums\CoinSource;
use App\Enums\NotificationType;
use App\Enums\OfferType;
use App\Enums\RewardStatus;
use App\Models\Business;
use App\Models\GamePlay;
use App\Models\GamePrize;
use App\Models\GameRun;
use App\Models\Product;
use App\Models\Reward;
use App\Models\User;
use App\Services\WhatsApp\GameWonMessageService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Playing the Food Tower games on a shop's page. Anyone plays, as often as
 * they like; a sign-in is needed only to take what was won. A win shows a few
 * of the shop's prizes and the customer takes one into their wallet. The same
 * prize is not held twice before it is used, and the coins that stay after a
 * loss come once a day per game.
 */
class GameService
{
    public function __construct(
        private readonly LoyaltyService $loyalty,
        private readonly NotificationService $notifications,
        private readonly GameWonMessageService $message,
        private readonly PrizeTerms $terms,
    ) {}

    /**
     * The games running at a shop, for its page.
     *
     * @return list<array<string, mixed>>
     */
    public function forShop(Business $business, ?User $customer): array
    {
        if (! GameSetupService::enabledFor($business) || $business->status !== BusinessStatus::Active) {
            return [];
        }
        $runs = GameRun::query()->where('business_id', $business->id)->live()->with(['prizes', 'safePrize'])->latest('id')->get()
            ->filter(fn (GameRun $r) => $this->usablePrizes($r)->isNotEmpty())->keyBy('game');
        $done = $customer === null ? collect() : GamePlay::query()->where('business_id', $business->id)
            ->where('customer_id', $customer->id)->where('won', true)->distinct()->pluck('game');

        $games = [];
        foreach (array_keys((array) config('games.levels')) as $i => $game) {
            if (! isset($runs[$game])) {
                continue;
            }
            $level = (array) config("games.levels.{$game}");
            $coins = $this->loyalty->isEnabled($business) && ! ($customer !== null && $this->coinsTaken($customer, $business, $game));
            $sure = $this->usableSafePrize($runs[$game]);
            $games[] = [
                'game' => $game,
                'name' => $level['name'],
                'level' => $i + 1,
                'goal' => (int) $level['goal'],
                // Coins are 0 when there are none to win here now; the shop's own small prize comes instead of them.
                'safe' => array_map(fn (int $at) => $sure?->at_layer === $at
                    ? ['at' => $at, 'coins' => 0, 'prize' => ['name' => $sure->name, 'normalPrice' => $sure->normal_price, 'price' => $sure->price]]
                    : ['at' => $at, 'coins' => $coins ? (int) $level['safe'][$at] : 0, 'prize' => null], array_keys($level['safe'])),
                'prizes' => min($runs[$game]->show_prizes, $this->usablePrizes($runs[$game])->count()),
                'endsAt' => $runs[$game]->ends_at->toIso8601String(),
                // Every level is open to someone showing the games.
                'won' => $done->contains($game) || (bool) $customer?->is_demo,
            ];
        }

        return $games;
    }

    /**
     * The shop's games that cannot be played now, for want of a prize.
     *
     * @return list<array{game: string, name: string}>
     */
    public function lockedFor(Business $business): array
    {
        if (! GameSetupService::enabledFor($business)) {
            return [];
        }
        $running = array_column($this->forShop($business, null), 'game');

        return collect((array) config('games.levels'))->except($running)
            ->map(fn (array $level, string $game) => ['game' => $game, 'name' => $level['name']])->values()->all();
    }

    /** @return array{token: string} */
    public function start(Business $business, string $game): array
    {
        $run = $this->openRun($business, $game);
        $token = Str::random(48);
        GamePlay::create([
            'token_hash' => GamePlay::hashOf($token),
            'business_id' => $business->id,
            'game_run_id' => $run->id,
            'game' => $game,
            'expires_at' => now()->addMinutes((int) config('games.play_minutes')),
        ]);

        return ['token' => $token];
    }

    /**
     * The tower stands or fell. Answers what it earned, to be taken with the
     * same token. Asked again, it answers the same.
     *
     * @return array{won: bool, coins: int, prizes: list<array<string, mixed>>}
     */
    public function finish(string $token, int $layers, ?User $customer = null): array
    {
        return DB::transaction(function () use ($token, $layers, $customer): array {
            $play = $this->play($token);
            if ($play->finished_at === null) {
                $level = (array) config("games.levels.{$play->game}");
                $layers = min($layers, (int) $level['goal']);
                // Layers that came faster than anyone can stack them do not count.
                $possible = (int) floor($play->created_at->diffInSeconds(now(), true) / $level['min_seconds'] * $level['goal']);
                $layers = min($layers, $possible);
                $won = $layers >= (int) $level['goal'];
                $prizes = $won ? $this->usablePrizes($play->run)->shuffle()->take($play->run->show_prizes) : $this->reachedSafePrize($play->run, $layers);
                $play->update([
                    'layers' => $layers,
                    'won' => $won,
                    'prize_ids' => $prizes->isEmpty() && ! $won ? null : $prizes->pluck('id')->values()->all(),
                    'coins' => $won || $prizes->isNotEmpty() ? 0 : $this->safeCoins($play, $level, $layers, $customer),
                    'finished_at' => now(),
                    'expires_at' => now()->addMinutes((int) config('games.play_minutes')),
                ]);
            }
            $ids = $play->prize_ids ?? [];
            $held = $customer === null ? [] : $this->held($customer, $play->business_id);

            return [
                'won' => $play->won,
                'coins' => $play->coins,
                'prizes' => GamePrize::query()->whereIn('id', $ids)->get()->map(fn (GamePrize $p) => [
                    'id' => $p->uuid,
                    'name' => $p->name,
                    'kind' => $p->kind,
                    'normalPrice' => $p->normal_price,
                    'price' => $p->price,
                    // Already in the wallet, waiting to be used.
                    'held' => in_array($p->id, $held, true),
                ])->all(),
            ];
        });
    }

    /**
     * Take what a play earned: the chosen prize (or the small one for getting
     * part of the way), or the sure coins.
     *
     * @return array{reward: Reward|null, coinsEarned: int, whatsapp: bool}
     *
     * @throws ValidationException
     */
    public function claim(User $customer, string $token, ?string $prizeId): array
    {
        $result = DB::transaction(function () use ($customer, $token, $prizeId): array {
            // One at a time for a customer: two plays taken together would give the same prize twice.
            User::query()->whereKey($customer->id)->lockForUpdate()->first();
            $play = $this->play($token);
            $business = Business::query()->findOrFail($play->business_id);
            if ($play->finished_at === null || $play->claimed_at !== null || (! $play->won && $play->coins === 0 && ! $play->prize_ids)) {
                throw ValidationException::withMessages(['token' => ['There is nothing left to take from this game. Play again.']]);
            }

            if (! $play->won && ! $play->prize_ids) {
                $given = 0;
                if (! $this->coinsTaken($customer, $business, $play->game)) {
                    $given = (int) ($this->loyalty->award($customer, CoinSource::Game, $business, ['amount' => $play->coins, 'reference' => $play])?->amount ?? 0);
                }
                $play->update(['claimed_at' => now(), 'customer_id' => $customer->id, 'coins' => $given]);

                return ['reward' => null, 'coinsEarned' => $given, 'business' => $business, 'run' => $play->run];
            }

            $prize = GamePrize::query()->where('uuid', (string) $prizeId)->whereIn('id', $play->prize_ids ?? [])->first();
            if ($prize === null) {
                throw ValidationException::withMessages(['prizeId' => ['Choose one of the prizes.']]);
            }
            if (in_array($prize->id, $this->held($customer, $business->id), true)) {
                throw ValidationException::withMessages(['prizeId' => ['This prize is already in your Rewards. Use it first, or take another one.']]);
            }
            $reward = Reward::create([
                'customer_id' => $customer->id,
                'business_id' => $business->id,
                'game_prize_id' => $prize->id,
                'title' => "{$prize->name} for ".OwnerAlertService::money($prize->price),
                'type' => $prize->kind === GamePrize::COMBO ? OfferType::Combo->value : OfferType::Flat->value,
                'normal_price' => $prize->normal_price,
                'pay_price' => $prize->price,
                'status' => RewardStatus::Active,
                'won_at' => now(),
                'expires_at' => $this->terms->until($business, now((string) config('app.business_timezone'))->addHours((int) config('games.prize_hours'))),
            ]);
            $business->increment('total_rewards');
            $play->update(['claimed_at' => now(), 'customer_id' => $customer->id]);

            return ['reward' => $reward, 'coinsEarned' => 0, 'business' => $business, 'run' => $play->run];
        });

        $whatsapp = false;
        if ($result['reward'] !== null) {
            $whatsapp = $this->message->covers($result['run'], $customer);
            $this->tell($customer, $result['business'], $result['run'], $result['reward']);
        }

        return ['reward' => $result['reward'], 'coinsEarned' => $result['coinsEarned'], 'whatsapp' => $whatsapp];
    }

    private function tell(User $customer, Business $business, GameRun $run, Reward $reward): void
    {
        $this->notifications->notify(
            $customer,
            NotificationType::RewardWon,
            'You won a prize! 🎉',
            "{$reward->title} at {$business->name}. Find it in your wallet.",
            ['link' => '/wallet', 'rewardId' => $reward->uuid],
        );
        if ($business->owner) {
            $name = config("games.levels.{$run->game}.name");
            $this->notifications->notify(
                $business->owner,
                NotificationType::SpinActivity,
                "A customer won a prize in {$name}",
                "{$customer->name} won {$reward->title}.",
                ['link' => "/business/games/{$run->game}"],
            );
        }
        $this->message->afterWin($run, $business, $customer, $reward);
    }

    private function openRun(Business $business, string $game): GameRun
    {
        $run = GameSetupService::enabledFor($business) && $business->status === BusinessStatus::Active
            ? GameRun::query()->where('business_id', $business->id)->where('game', $game)->live()->with('prizes')->latest('id')->first()
            : null;
        if ($run === null || $this->usablePrizes($run)->isEmpty()) {
            throw ValidationException::withMessages(['game' => ['This game is closed right now.']]);
        }

        return $run;
    }

    private function play(string $token): GamePlay
    {
        $play = GamePlay::query()->where('token_hash', GamePlay::hashOf($token))->lockForUpdate()->with('run.prizes')->first();
        if ($play === null || $play->expires_at->isPast()) {
            throw ValidationException::withMessages(['token' => ['This game is too old. Play again.']]);
        }

        return $play;
    }

    /** Prizes whose every dish is on the menu and in stock. @return Collection<int, GamePrize> */
    private function usablePrizes(GameRun $run): Collection
    {
        return $this->usable($run->prizes);
    }

    private function usableSafePrize(GameRun $run): ?GamePrize
    {
        return $run->safePrize === null ? null : $this->usable(collect([$run->safePrize]))->first();
    }

    /** What losing after this many layers still wins. @return Collection<int, GamePrize> */
    private function reachedSafePrize(GameRun $run, int $layers): Collection
    {
        $prize = $this->usableSafePrize($run);

        return $prize !== null && $layers >= $prize->at_layer ? collect([$prize]) : collect();
    }

    /** @param  Collection<int, GamePrize>  $prizes @return Collection<int, GamePrize> */
    private function usable(Collection $prizes): Collection
    {
        $needed = $prizes->flatMap(fn (GamePrize $p) => array_column($p->items, 'product_id'))->unique();
        $there = Product::query()->whereIn('id', $needed)->where('is_visible', true)->where('in_stock', true)->pluck('id')->all();

        return $prizes->filter(fn (GamePrize $p) => array_diff(array_column($p->items, 'product_id'), $there) === [])->values();
    }

    /** Game prizes this customer holds here, not used yet. @return list<int> */
    private function held(User $customer, int $businessId): array
    {
        // Shown to one shop after another: the same prize can be won again.
        if ($customer->is_demo) {
            return [];
        }

        return Reward::query()->where('customer_id', $customer->id)->where('business_id', $businessId)
            ->where('status', RewardStatus::Active->value)->where('expires_at', '>', now())
            ->whereNotNull('game_prize_id')->pluck('game_prize_id')->all();
    }

    /** @param  array<string, mixed>  $level */
    private function safeCoins(GamePlay $play, array $level, int $layers, ?User $customer): int
    {
        $business = Business::query()->findOrFail($play->business_id);
        if (! $this->loyalty->isEnabled($business) || ($customer !== null && $this->coinsTaken($customer, $business, $play->game))) {
            return 0;
        }

        return (int) collect($level['safe'])->filter(fn (int $coins, int $at) => $at <= $layers)->max();
    }

    /** This game's coins already came today (the shop's day). */
    private function coinsTaken(User $customer, Business $business, string $game): bool
    {
        return GamePlay::query()->where('customer_id', $customer->id)->where('business_id', $business->id)->where('game', $game)
            ->where('won', false)->where('coins', '>', 0)->where('claimed_at', '>=', SpinnerService::startOfToday())->exists();
    }
}
