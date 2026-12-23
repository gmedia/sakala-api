<?php

declare(strict_types=1);

namespace App\Data\Usage;

use App\Models\ProjectUsageDay;
use App\Models\WorkspaceUsageDay;
use App\Services\Usage\UsagePolicy;

/** Container, job, and build time of a day, or of the counted days of a period. */
final readonly class ComputeUsageData
{
    public function __construct(
        public int $webContainerMinutes = 0,
        public int $workerContainerMinutes = 0,
        public int $jobSeconds = 0,
        public int $buildSeconds = 0,
        public int $memoryMbMinutes = 0,
        public float $cpuCoreMinutes = 0.0,
        /** The lowest of what is summed; null when no container ran or should have run. */
        public ?float $coverageRatio = null,
        public int $incompleteDays = 0,
    ) {}

    /** A counted day without a row used nothing. */
    public static function ofDay(ProjectUsageDay|WorkspaceUsageDay|null $day): self
    {
        if ($day === null) {
            return new self;
        }

        return new self(
            $day->web_container_minutes,
            $day->worker_container_minutes,
            $day->job_seconds,
            $day->build_seconds,
            $day->memory_mb_minutes,
            $day->cpu_core_minutes,
            $day->coverage_ratio,
            UsagePolicy::isComplete($day->coverage_ratio) === false ? 1 : 0,
        );
    }

    /**
     * Null without any counted day: unknown, not zero.
     *
     * @param  list<self>  $days
     */
    public static function total(array $days): ?self
    {
        if ($days === []) {
            return null;
        }

        $ratios = array_filter(array_column($days, 'coverageRatio'), static fn (?float $ratio): bool => $ratio !== null);

        return new self(
            array_sum(array_column($days, 'webContainerMinutes')),
            array_sum(array_column($days, 'workerContainerMinutes')),
            array_sum(array_column($days, 'jobSeconds')),
            array_sum(array_column($days, 'buildSeconds')),
            array_sum(array_column($days, 'memoryMbMinutes')),
            round((float) array_sum(array_column($days, 'cpuCoreMinutes')), 4),
            $ratios === [] ? null : min($ratios),
            array_sum(array_column($days, 'incompleteDays')),
        );
    }
}
