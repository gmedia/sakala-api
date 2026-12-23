<?php

declare(strict_types=1);

namespace App\Data\Usage;

use App\Enums\UsageDayState;
use Carbon\CarbonImmutable;

/** One day of a usage report. Figures are null unless the day was counted. */
final readonly class UsageReportDayData
{
    public function __construct(
        public string $day,
        public UsageDayState $state,
        public ?CarbonImmutable $computedAt = null,
        public ?ComputeUsageData $compute = null,
        /** Of a workspace only; storage belongs to no project. */
        public ?StorageUsageData $storage = null,
    ) {}
}
