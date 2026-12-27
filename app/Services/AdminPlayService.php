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
use Illuminate\Support\Carbon;

/**
 * The wheel and the games of every shop, for the admin: where they run, how
 * often they were played, and which customer won what.
 */
class AdminPlayService
{
    /** From the first day. */
    public const ALL = 'all';

    /** `7d` is today and the six days before it. */
    public const PERIODS = ['today', 'yesterday', '7d', self::ALL];

    private const PER_PAGE = 20;

    public function __construct(private readonly GameSetupService $games) {}

    /**
     * All shops together. Plays and prizes won count on their own day, a taken
     * prize on the day the shop gave it.
     *
     * @return array{shops: int, shopsOn: int, plays: int, playsToday: int, won: int, taken: int}
     */
    public function totals(string $period = self::ALL): array
    {
        $today = SpinnerService::startOfToday();
        $played = fn (): Builder => GamePlay::query()->whereNotNull('finished_at');
        $rewards = fn (): Builder => Reward::query()->fromPlay();

        return [
            'shops' => $this->withPlays()->count(),
            'shopsOn' => $this->withPlays()->where(fn (Builder $q) => $this->on($q))->count(),
            'plays' => $this->during(Spin::query(), 'created_at', $period)->count()
                + $this->during($played(), 'finished_at', $period)->count(),
            'playsToday' => Spin::query()->where('created_at', '>=', $today)->count() + $played()->where('finished_at', '>=', $today)->count(),
            'won' => $this->during($rewards(), 'won_at', $period)->count(),
            'taken' => $this->taken($rewards(), $period)->count(),
        ];
    }

    /**
     * Every shop that has, or once had, the wheel or a game: those that run now first.
     *
     * @return list<array<string, mixed>>
     */
    public function shops(string $period = self::ALL): array
    {
        $on = $this->withPlays()->where(fn (Builder $q) => $this->on($q))->pluck('id')->flip();

        return $this->withPlays()
            ->withCount([
                'spins' => fn (Builder $q) => $this->during($q, 'created_at', $period),
                'gamePlays as games_count' => fn (Builder $q) => $this->during($q->whereNotNull('finished_at'), 'finished_at', $period),
                'rewards as won_count' => fn (Builder $q) => $this->during($q->fromPlay(), 'won_at', $period),
                'rewards as taken_count' => fn (Builder $q) => $this->taken($q->fromPlay(), $period),
            ])
            ->orderBy('name')->get(['id', 'uuid', 'name', 'city'])
            ->map(fn (Business $b): array => [
                'id' => $b->uuid,
                'name' => $b->name,
                'city' => $b->city,
                'on' => $on->has($b->id),
                'plays' => (int) $b->spins_count + (int) $b->games_count,
                'won' => (int) $b->won_count,
                'taken' => (int) $b->taken_count,
            ])
            ->sortByDesc(fn (array $s): array => [$s['on'], $s['plays']])->values()->all();
    }

    /**
     * One shop: how each game stands now, and its numbers in the period.
     *
     * @return list<array<string, mixed>>
     */
    public function games(Business $business, string $period = self::ALL): array
    {
        return array_map(function (array $box) use ($business, $period): array {
            $spin = $box['game'] === GameSetupService::SPIN;
            $plays = $spin
                ? $business->spins()
                : $business->gamePlays()->where('game', $box['game'])->whereNotNull('finished_at');
            $playedAt = $spin ? 'created_at' : 'finished_at';
            $last = (clone $plays)->max($playedAt);
            $rewards = fn (): Builder => Reward::query()->where('business_id', $business->id)->wonIn($box['game']);
            $won = $this->during($rewards(), 'won_at', $period);
            $wasSet = $spin
                ? $last !== null || $business->offers()->count() >= SpinnerService::MIN_PRIZES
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
                'plays' => $this->during($plays->getQuery(), $playedAt, $period)->count(),
                'lastPlayedAt' => $last === null ? null : now()->parse($last)->toIso8601String(),
                'people' => (clone $won)->distinct()->count('customer_id'),
                'won' => $won->count(),
                'taken' => $this->taken($rewards(), $period)->count(),
            ];
        }, $this->games->overview($business));
    }

    /**
     * Who won what at a shop, the newest first. In a period: those won in it and not
     * taken yet, those taken in it, and all who won or took one in it.
     *
     * @param  array{period?: string|null, game?: string|null, result?: string|null, page?: int|null}  $filters  validated
     * @return array{counts: array{all: int, waiting: int, taken: int}, winners: LengthAwarePaginator<int, Reward>}
     */
    public function winners(Business $business, array $filters): array
    {
        $period = $filters['period'] ?? self::ALL;
        $rewards = fn (): Builder => Reward::query()->where('business_id', $business->id)->fromPlay()
            ->when($filters['game'] ?? null, fn (Builder $q, string $game) => $q->wonIn($game));
        $taken = $this->taken($rewards(), $period);
        $waiting = $this->during($rewards(), 'won_at', $period)->where('status', '!=', RewardStatus::Redeemed->value);
        $all = $period === self::ALL ? $rewards() : $rewards()->where(fn (Builder $q) => $q
            ->where(fn (Builder $w) => $this->during($w, 'won_at', $period))
            ->orWhere(fn (Builder $t) => $this->taken($t, $period)));
        $counts = ['all' => (clone $all)->count(), 'waiting' => (clone $waiting)->count(), 'taken' => (clone $taken)->count()];

        $shown = match ($filters['result'] ?? 'all') {
            'taken' => $taken,
            'waiting' => $waiting,
            default => $all,
        };

        return [
            'counts' => $counts,
            'winners' => $shown->with(['customer:id,name,phone,is_demo', 'gamePrize:id,game_run_id', 'gamePrize.run:id,game'])
                ->latest('won_at')->latest('id')
                ->paginate(self::PER_PAGE, ['*'], 'page', max(1, (int) ($filters['page'] ?? 1))),
        ];
    }

    /**
     * Only what happened in the period, by India's days.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    private function during(Builder $query, string $column, string $period): Builder
    {
        $day = fn (int $ago): Carbon => SpinnerService::today()->subDays($ago)->setTimezone((string) config('app.timezone'));

        return match ($period) {
            'today' => $query->where($column, '>=', $day(0)),
            'yesterday' => $query->where($column, '>=', $day(1))->where($column, '<', $day(0)),
            '7d' => $query->where($column, '>=', $day(6)),
            default => $query,
        };
    }

    /**
     * Prizes the shop gave in the period.
     *
     * @param  Builder<Reward>  $query
     * @return Builder<Reward>
     */
    private function taken(Builder $query, string $period): Builder
    {
        return $this->during($query->where('status', RewardStatus::Redeemed->value), 'redeemed_at', $period);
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
