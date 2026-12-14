<?php

namespace App\Support;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Where one-time sign-in codes and tickets are kept.
 *
 * The app's default cache may be the "null" store, which forgets everything at
 * once: a code put there could never be checked. This picks the first store
 * that really keeps things -- the default, then the rate limiter's, then files.
 */
final class SecureCache
{
    public static function store(): Repository
    {
        foreach ([config('cache.default'), config('cache.limiter'), 'file'] as $name) {
            if (is_string($name) && $name !== '' && $name !== 'null' && config("cache.stores.{$name}") !== null) {
                return Cache::store($name);
            }
        }

        return Cache::store('file');
    }
}
