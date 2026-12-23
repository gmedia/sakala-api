<?php

declare(strict_types=1);

namespace App\Data\Usage;

use App\Enums\UsageDayState;

/** The usage of one workspace or project over a period. */
final readonly class UsageReportData
{
    /**
     * @param  list<UsageReportDayData>  $days  Every day of the period, oldest first.
     * @param  list<UsageReportProjectData>  $projects  Of a workspace: the projects with the most container time.
     */
    public function __construct(
        /** The workspace or the project. */
        public string $subjectId,
        public UsagePeriodData $period,
        public array $days,
        public array $projects = [],
        public int $projectsCount = 0,
    ) {}

    public function totalCompute(): ?ComputeUsageData
    {
        return ComputeUsageData::total(array_values(array_filter(
            array_map(static fn (UsageReportDayData $day): ?ComputeUsageData => $day->compute, $this->days),
            static fn (?ComputeUsageData $compute): bool => $compute !== null,
        )));
    }

    public function totalStorage(): ?StorageUsageData
    {
        return StorageUsageData::total(array_values(array_filter(
            array_map(static fn (UsageReportDayData $day): ?StorageUsageData => $day->storage, $this->days),
            static fn (?StorageUsageData $storage): bool => $storage !== null,
        )));
    }

    public function daysIn(UsageDayState $state): int
    {
        return count(array_filter($this->days, static fn (UsageReportDayData $day): bool => $day->state === $state));
    }

    /** Whether no day of the period can change any more. */
    public function isFinal(): bool
    {
        return array_filter($this->days, static fn (UsageReportDayData $day): bool => $day->state->isOpen()) === [];
    }
}
