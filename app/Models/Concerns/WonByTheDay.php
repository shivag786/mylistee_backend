<?php

namespace App\Models\Concerns;

use App\Models\Business;
use App\Models\User;
use App\Services\SpinnerService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A prize (of the wheel or of a game) that may be won only in some hours of the
 * day, and only so many times a day. Hours are the shop's wall clock.
 *
 * @property string|null $daily_from
 * @property string|null $daily_to
 * @property int|null $daily_limit
 */
trait WonByTheDay
{
    /** How many are left at all, whatever the day; null = no limit. */
    protected function stockLeft(): ?int
    {
        return null;
    }

    /** How many can be won in a day; null = no limit, and always while daily counts are off. */
    public function perDay(): ?int
    {
        return config('spin.daily_counts') ? $this->daily_limit : null;
    }

    /** How many can still be won today; null = no limit. People showing the games do not count. */
    public function leftToday(): ?int
    {
        $perDay = $this->perDay();
        if ($perDay === null) {
            return $this->stockLeft();
        }
        $won = $this->rewards()->where('won_at', '>=', SpinnerService::startOfToday())
            ->whereNotIn('customer_id', User::query()->select('id')->where('is_demo', true))->count();

        return min(max(0, $perDay - $won), $this->stockLeft() ?? PHP_INT_MAX);
    }

    public function isInHours(?Carbon $at = null): bool
    {
        if ($this->daily_from === null || $this->daily_to === null) {
            return true;
        }
        $now = self::shopClock($at)->format('H:i:s');
        [$from, $to] = [self::clock($this->daily_from), self::clock($this->daily_to)];

        // 22:00 to 02:00 goes past midnight.
        return $to > $from ? $now >= $from && $now < $to : $now >= $from || $now < $to;
    }

    public function canBeWonNow(): bool
    {
        return $this->isInHours() && $this->leftToday() !== 0;
    }

    /** The first moment from `$at` on when it can be won. */
    public function nextFrom(Carbon $at): Carbon
    {
        $at = self::shopClock($at);
        if ($at->isSameDay(SpinnerService::today()) && $this->leftToday() === 0) {
            $at = SpinnerService::today()->addDay();
        }
        if ($this->isInHours($at)) {
            return $at;
        }
        $start = $at->copy()->setTimeFromTimeString(self::clock((string) $this->daily_from));

        return $start->lt($at) ? $start->addDay() : $start;
    }

    /**
     * The first moment from now on when the shop's games can be played and one of these
     * can be won: now itself when that is so already. Null when there is none in sight.
     *
     * @param  Collection<int, covariant self>  $prizes
     */
    public static function nextMoment(Collection $prizes, Business $business): ?Carbon
    {
        $at = $business->playsFrom(now());
        for ($i = 0; $i < 10 && $prizes->isNotEmpty(); $i++) {
            $open = $business->playsFrom($prizes->map(fn (self $p) => $p->nextFrom($at))->sort()->first());
            if ($open->equalTo($at)) {
                return $at;
            }
            $at = $open;
        }

        return null;
    }

    /** When today's hours are over; null = no hours. Asked only while it is in them. */
    public function hoursEnd(): ?Carbon
    {
        if ($this->daily_from === null || $this->daily_to === null) {
            return null;
        }
        $now = self::shopClock();
        $end = $now->copy()->setTimeFromTimeString(self::clock($this->daily_to));

        return $end->lte($now) ? $end->addDay() : $end;
    }

    /**
     * When the last of these prizes is over for today; null when one of them has no hours.
     *
     * @param  Collection<int, covariant self>  $prizes
     */
    public static function lastHoursEnd(Collection $prizes): ?Carbon
    {
        $ends = $prizes->map(fn (self $p) => $p->hoursEnd());

        return $ends->contains(null) ? null : $ends->sort()->last();
    }

    /**
     * "Only 3 left": how many of these can still be won today, and whether that is all there is.
     * Null when none is counted, or there are too many left to be worth telling.
     *
     * @param  Collection<int, covariant self>  $prizes
     * @return array{count: int, all: bool}|null
     */
    public static function leftOf(Collection $prizes): ?array
    {
        $left = $prizes->map(fn (self $p) => $p->leftToday());
        $counted = $left->filter(fn (?int $n) => $n !== null);
        $count = (int) $counted->sum();

        return $counted->isEmpty() || $count > (int) config('spin.show_left_upto') ? null : ['count' => $count, 'all' => $counted->count() === $left->count()];
    }

    /** "16:00" for the panel, or null. */
    public static function hourLabel(?string $time): ?string
    {
        return $time === null ? null : substr(self::clock($time), 0, 5);
    }

    private static function shopClock(?Carbon $at = null): Carbon
    {
        return ($at ?? now())->copy()->setTimezone((string) config('app.business_timezone', 'Asia/Kolkata'));
    }

    private static function clock(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }
}
