<?php

namespace App\Support;

use App\Services\SpinnerService;

/** The festival the shop front wears today (config/festivals.php). */
class Festival
{
    public static function today(): ?string
    {
        $today = SpinnerService::today()->toDateString();
        foreach ((array) config('festivals') as $festival) {
            if ($today >= $festival['from'] && $today <= $festival['to']) {
                return $festival['key'];
            }
        }

        return null;
    }
}
