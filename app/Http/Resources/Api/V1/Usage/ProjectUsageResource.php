<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Usage;

use App\Data\Usage\UsageReportDayData;
use App\Enums\UsageDayState;
use Illuminate\Http\Request;

final class ProjectUsageResource extends UsageReportResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $report = $this->resource;
        $compute = $report->totalCompute();

        return [
            'project_id' => $report->subjectId,
            /**
             * As in the workspace's usage, plus `moved_days`.
             *
             * @var array{from: string, to: string, timezone: string, is_final: bool, closed_days: int, metered_days: int, pending_days: int, missed_days: int, unavailable_days: int, moved_days: int}
             */
            'period' => [...$this->period(), 'moved_days' => $report->daysIn(UsageDayState::Moved)],
            /**
             * Sums over the counted days (`closed` and `metered`); `null` while there is none.
             *
             * @var array{web_container_minutes: int, worker_container_minutes: int, job_seconds: int, build_seconds: int, memory_mb_minutes: int, cpu_core_minutes: float, coverage_ratio: float|null, is_complete: bool|null, incomplete_days: int}|null
             */
            'totals' => $compute === null ? null : self::computeTotal($compute),
            /**
             * Every day of the period, oldest first, with the states of the workspace's usage and one more: `moved`,
             * a day counted for the workspace the project was moved out of. Storage belongs to the workspace, so it
             * is not here.
             *
             * @var list<array{day: string, state: 'closed'|'metered'|'pending'|'missed'|'unavailable'|'moved', computed_at: string|null, compute: array{web_container_minutes: int, worker_container_minutes: int, job_seconds: int, build_seconds: int, memory_mb_minutes: int, cpu_core_minutes: float, coverage_ratio: float|null, is_complete: bool|null}|null}>
             */
            'days' => array_map(static fn (UsageReportDayData $day): array => [
                'day' => $day->day,
                'state' => $day->state->value,
                'computed_at' => $day->computedAt?->toAtomString(),
                'compute' => $day->compute === null ? null : self::compute($day->compute),
            ], $report->days),
        ];
    }
}
