<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * "Every day until the shop stops it", for wheel prizes and games: kept as an end
 * far away, so everything that asks "is it over?" stays right, and told as no end.
 */
final class Always
{
    /** Within what every database date can hold. */
    public const DAY = '2037-12-31';

    public static function is(?Carbon $end): bool
    {
        return $end !== null && $end->toDateString() >= self::DAY;
    }

    /** The end to tell, or null when there is none. */
    public static function end(?Carbon $end): ?Carbon
    {
        return self::is($end) ? null : $end;
    }
}
