<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Support\Usage\UsageDay;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** The flag, retention, and fixed rules of usage metering (docs/USAGE_METERING.md). */
final class UsagePolicy
{
    /** Months the daily rows and the samples behind them are kept. */
    public const DEFAULT_RETENTION_MONTHS = 13;

    /** A day closes this many days after it started: D-3 closes while D-1 and D-2 stay open to late data. */
    public const CLOSES_AFTER_DAYS = 3;

    /** Below this share of the day seen, a comparison says nothing, and the day must not be billed. */
    public const MIN_COVERAGE = 0.95;

    /** Accepted variance of container and build time per node and day. */
    public const MAX_TIME_VARIANCE = 0.02;

    /** Accepted variance of database and bucket size, or MAX_STORAGE_VARIANCE_BYTES if that is more. */
    public const MAX_STORAGE_VARIANCE = 0.01;

    public const MAX_STORAGE_VARIANCE_BYTES = 1_048_576;

    /** Nodes report sizes about once a minute; an older one is not today's size any more. */
    public const STORAGE_STALE_AFTER_SECONDS = 900;

    /** Hour of the WIB day by which the day before must be metered; runs start at 00.30. */
    public const EXPECTED_BY_HOUR = 3;

    /** Longest period one request may read, in days. */
    public const MAX_PERIOD_DAYS = 92;

    /** Days read when a request names no start, the last one included. */
    public const DEFAULT_PERIOD_DAYS = 30;

    public static function enabled(): bool
    {
        return config('sakala.usage_metering.enabled') === true;
    }

    /** Whether enough was seen to trust the figures; null when there was nothing to see. */
    public static function isComplete(?float $coverageRatio): ?bool
    {
        return $coverageRatio === null ? null : $coverageRatio >= self::MIN_COVERAGE;
    }

    public function retentionMonths(): int
    {
        $months = config('sakala.usage_metering.retention_months');

        return max(1, filled($months) ? (int) $months : self::DEFAULT_RETENTION_MONTHS);
    }

    /** The oldest day still kept. */
    public function oldestKeptDay(CarbonInterface $now): UsageDay
    {
        return UsageDay::containing(CarbonImmutable::instance($now)->subMonthsNoOverflow($this->retentionMonths()));
    }
}
