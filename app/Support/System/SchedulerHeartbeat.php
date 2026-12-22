<?php

declare(strict_types=1);

namespace App\Support\System;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * When the scheduler last ran, in the shared cache: written every minute by
 * `platform:heartbeat`, read by `platform:health`. Kept without an expiry, so
 * a scheduler that stopped long ago still shows since when.
 */
final class SchedulerHeartbeat
{
    public const CACHE_KEY = 'platform:scheduler-heartbeat';

    public function record(): void
    {
        Cache::forever(self::CACHE_KEY, now()->getTimestamp());
    }

    /** Null when it never ran, or since the cache was last emptied. */
    public function lastAt(): ?CarbonImmutable
    {
        $timestamp = Cache::get(self::CACHE_KEY);

        return is_numeric($timestamp) ? CarbonImmutable::createFromTimestampUTC((int) $timestamp) : null;
    }
}
