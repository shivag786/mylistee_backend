<?php

namespace App\Support;

use Illuminate\Database\LostConnectionDetector;
use PDOException;
use Throwable;

/**
 * The database could not be reached: the shared MySQL server restarting,
 * refusing connections or out of connections. That has happened in short
 * bursts on live since September, and it is no fault of the request, so the
 * API answers 503 "try again" instead of a 500. The web panel and the apps
 * keep the person signed in and retry on a 503 rather than logging them out.
 */
final class DatabaseOutage
{
    /**
     * MySQL error numbers meaning "no connection": too many connections (1040),
     * user over max_user_connections (1203), can't connect (2002, 2003),
     * server gone away (2006), lost connection mid-query (2013).
     */
    private const CODES = ['1040', '1203', '2002', '2003', '2006', '2013'];

    public static function is(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (! $current instanceof PDOException) {
                continue;
            }
            if (preg_match('/SQLSTATE\[[0-9A-Z]{5}\] \[(\d{4})\]/', $current->getMessage(), $m)
                && in_array($m[1], self::CODES, true)) {
                return true;
            }
            if ((new LostConnectionDetector)->causedByLostConnection($current)) {
                return true;
            }
        }

        return false;
    }
}
