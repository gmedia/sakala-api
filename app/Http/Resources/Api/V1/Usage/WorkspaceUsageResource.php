<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Usage;

use App\Data\Usage\UsageReportDayData;
use App\Data\Usage\UsageReportProjectData;
use Illuminate\Http\Request;

final class WorkspaceUsageResource extends UsageReportResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $report = $this->resource;
        $compute = $report->totalCompute();
        $storage = $report->totalStorage();

        return [
            'workspace_id' => $report->subjectId,
            /**
             * The WIB days read, and how many are in each state. `is_final` is true once no day of the period can
             * change any more: none is `metered` or `pending`.
             *
             * @var array{from: string, to: string, timezone: string, is_final: bool, closed_days: int, metered_days: int, pending_days: int, missed_days: int, unavailable_days: int}
             */
            'period' => $this->period(),
            /**
             * Sums over the counted days (`closed` and `metered`); `null` while there is none, which is unknown, not
             * zero. `coverage_ratio` is the lowest day, `incomplete_days` how many counted days are below 0.95: their
             * figures are a lower bound.
             *
             * @var array{compute: array{web_container_minutes: int, worker_container_minutes: int, job_seconds: int, build_seconds: int, memory_mb_minutes: int, cpu_core_minutes: float, coverage_ratio: float|null, is_complete: bool|null, incomplete_days: int}|null, storage: array{database: array{bytes_max: int|null, byte_hours: int|null}|null, bucket: array{bytes_max: int|null, byte_hours: int|null}|null, valkey: array{used_bytes_max: int|null, reserved_byte_hours: int|null}|null, coverage_ratio: float, is_complete: bool, incomplete_days: int}|null}
             */
            'totals' => [
                'compute' => $compute === null ? null : self::computeTotal($compute),
                'storage' => $storage === null ? null : self::storageTotal($storage),
            ],
            /**
             * Every day of the period, oldest first. `compute` and `storage` are `null` unless the day is `closed`
             * (final) or `metered` (may still change): a `pending` day is not counted yet, a `missed` one never can
             * be, and an `unavailable` one is from before metering began. In `compute`, `coverage_ratio` and
             * `is_complete` are `null` when no container ran or should have run. In `storage`, a kind is `null` when
             * the workspace had nothing of it, and its figures are `null` when it had, but no size was ever known.
             *
             * @var list<array{day: string, state: 'closed'|'metered'|'pending'|'missed'|'unavailable', computed_at: string|null, compute: array{web_container_minutes: int, worker_container_minutes: int, job_seconds: int, build_seconds: int, memory_mb_minutes: int, cpu_core_minutes: float, coverage_ratio: float|null, is_complete: bool|null}|null, storage: array{database: array{bytes_max: int|null, byte_hours: int|null}|null, bucket: array{bytes_max: int|null, byte_hours: int|null}|null, valkey: array{used_bytes_max: int|null, reserved_byte_hours: int|null}|null, coverage_ratio: float, is_complete: bool}|null}>
             */
            'days' => array_map(static fn (UsageReportDayData $day): array => [
                'day' => $day->day,
                'state' => $day->state->value,
                'computed_at' => $day->computedAt?->toAtomString(),
                'compute' => $day->compute === null ? null : self::compute($day->compute),
                'storage' => $day->storage === null ? null : self::storage($day->storage),
            ], $report->days),
            /**
             * Projects with any counted day, the most container time first, at most 100. `present` is in the
             * workspace, `deleted` waits to be purged, and `gone` was purged or moved to another workspace: then
             * `name` and `slug` are `null`.
             *
             * @var list<array{project_id: string, state: 'present'|'deleted'|'gone', name: string|null, slug: string|null, web_container_minutes: int, worker_container_minutes: int, job_seconds: int, build_seconds: int, memory_mb_minutes: int, cpu_core_minutes: float, coverage_ratio: float|null, is_complete: bool|null, incomplete_days: int}>
             */
            'projects' => array_map(static fn (UsageReportProjectData $project): array => [
                'project_id' => $project->projectId,
                'state' => $project->state->value,
                'name' => $project->name,
                'slug' => $project->slug,
                ...self::computeTotal($project->compute),
            ], $report->projects),
            /**
             * All projects with any counted day; more than `projects` holds when it was cut at 100.
             *
             * @var int
             */
            'projects_count' => $report->projectsCount,
        ];
    }
}
