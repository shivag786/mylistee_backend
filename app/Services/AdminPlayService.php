<?php

namespace App\Services;

use App\Enums\BusinessStatus;
use App\Enums\RewardStatus;
use App\Models\Business;
use App\Models\GamePlay;
use App\Models\Reward;
use App\Models\Spin;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The wheel and the games of every shop, for the admin: where they run, how
 * often they were played, and which customer won what.
 */
class AdminPlayService
{
    private const PER_PAGE = 20;

    public function __construct(private readonly GameSetupService $games) {}

    /**
     * All shops together, from the first day.
     *
     * @return array{shops: int, shopsOn: int, plays: int, playsToday: int, won: int, taken: int}
     */
    public function totals(): array
    {
        $today = SpinnerService::startOfToday();
        $played = fn (): Builder => GamePlay::query()->whereNotNull('finished_at');
        $won = Reward::query()->fromPlay();

        return [
            'shops' => $this->withPlays()->count(),
            'shopsOn' => $this->withPlays()->where(fn (Builder $q) => $this->on($q))->count(),
            'plays' => Spin::query()->count() + $played()->count(),
            'playsToday' => Spin::query()->where('created_at', '>=', $today)->count() + $played()->where('finished_at', '>=', $today)->count(),
            'won' => (clone $won)->count(),
            'taken' => (clone $won)->where('status', RewardStatus::Redeemed->value)->count(),
        ];
    }

    /**
     * Every shop that has, or once had, the wheel or a game: those that run now first.
     *
     * @return list<array<string, mixed>>
     */
    public function shops(): array
    {
        $on = $this->withPlays()->where(fn (Builder $q) => $this->on($q))->pluck('id')->flip();

        return $this->withPlays()
            ->withCount([
                'spins',
                'gamePlays as games_count' => fn (Builder $q) => $q->whereNotNull('finished_at'),
                'rewards as won_count' => fn (Builder $q) => $q->fromPlay(),
            ])
            ->orderBy('name')->get(['id', 'uuid', 'name', 'city'])
            ->map(fn (Business $b): array => [
                'id' => $b->uuid,
                'name' => $b->name,
                'city' => $b->city,
                'on' => $on->has($b->id),
                'plays' => (int) $b->spins_count + (int) $b->games_count,
                'won' => (int) $b->won_count,
            ])
            ->sortByDesc(fn (array $s): array => [$s['on'], $s['plays']])->values()->all();
    }

    /**
     * One shop: how each game stands, from its first day.
     *
     * @return list<array<string, mixed>>
     */
    public function games(Business $business): array
    {
        return array_map(function (array $box) use ($business): array {
            $spin = $box['game'] === GameSetupService::SPIN;
            $plays = $spin
                ? $business->spins()
                : $business->gamePlays()->where('game', $box['game'])->whereNotNull('finished_at');
            $last = (clone $plays)->max($spin ? 'created_at' : 'finished_at');
            $count = $plays->count();
            $wasSet = $spin
                ? $count > 0 || $business->offers()->count() >= SpinnerService::MIN_PRIZES
                : $business->gameRuns()->where('game', $box['game'])->exists();

            return [
                'game' => $box['game'],
                'name' => $box['name'],
                'state' => match (true) {
                    $business->status === BusinessStatus::Active && $box['running'] => 'on',
                    $box['run'] !== null && ! $box['running'] => 'later',
                    $wasSet => 'stopped',
                    default => 'never',
                },
                'openNow' => $box['times']['openNow'],
                'startsAt' => $box['run']['startsAt'] ?? null,
                'endsAt' => $box['endsAt'],
                'plays' => $count,
                'lastPlayedAt' => $last === null ? null : now()->parse($last)->toIso8601String(),
                'people' => $box['people'],
                'won' => $box['won'],
                'taken' => $box['used'],
            ];
        }, $this->games->overview($business));
    }

    /**
     * Who won what at a shop, the newest first.
     *
     * @param  array{game?: string|null, result?: string|null, page?: int|null}  $filters  validated
     * @return array{counts: array{all: int, waiting: int, taken: int}, winners: LengthAwarePaginator<int, Reward>}
     */
    public function winners(Business $business, array $filters): array
    {
        $won = $business->rewards()->fromPlay()->when($filters['game'] ?? null, fn (Builder $q, string $game) => $q->wonIn($game));
        $taken = (clone $won)->where('status', RewardStatus::Redeemed->value);
        $waiting = (clone $won)->where('status', '!=', RewardStatus::Redeemed->value);
        $counts = ['all' => (clone $won)->count(), 'waiting' => (clone $waiting)->count(), 'taken' => (clone $taken)->count()];

        $shown = match ($filters['result'] ?? 'all') {
            'taken' => $taken,
            'waiting' => $waiting,
            default => $won,
        };

        return [
            'counts' => $counts,
            'winners' => $shown->with(['customer:id,name,phone,is_demo', 'gamePrize:id,game_run_id', 'gamePrize.run:id,game'])
                ->latest('won_at')->latest('id')
                ->paginate(self::PER_PAGE, ['*'], 'page', max(1, (int) ($filters['page'] ?? 1))),
        ];
    }

    /** @return Builder<Business> */
    private function withPlays(): Builder
    {
        return Business::query()->where(fn (Builder $q) => $q->has('spins')
            ->orHas('gameRuns')
            ->orHas('offers', '>=', SpinnerService::MIN_PRIZES));
    }

    /** The wheel turns, or a game runs. @param  Builder<Business>  $query */
    private function on(Builder $query): void
    {
        $query->where('status', BusinessStatus::Active->value)->where(fn (Builder $q) => $q
            ->whereHas('offers', fn (Builder $o) => $o->live(), '>=', SpinnerService::MIN_PRIZES)
            ->orWhereHas('gameRuns', fn (Builder $r) => $r->live()));
    }
}
