<?php

declare(strict_types=1);

namespace App\Actions\Usage;

use App\Data\Admin\TimeRangeData;
use App\Data\Usage\ComputeUsageData;
use App\Data\Usage\StorageUsageData;
use App\Data\Usage\StoredBytesData;
use App\Data\Usage\UsagePeriodData;
use App\Data\Usage\UsageReportData;
use App\Data\Usage\UsageReportDayData;
use App\Data\Usage\UsageReportProjectData;
use App\Enums\UsageProjectState;
use App\Enums\UsageStorageKind;
use App\Models\MeteredDay;
use App\Models\Project;
use App\Models\ProjectUsageDay;
use App\Models\Workspace;
use App\Models\WorkspaceStorageSample;
use App\Models\WorkspaceUsageDay;
use App\Services\Usage\UsageJournal;
use App\Services\Usage\UsagePolicy;
use App\Support\Usage\UsageDay;
use App\Support\Usage\UsageRatio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** The metered usage of one workspace per day, and per project over the period. Reads only what usage:meter stored. */
final class GetWorkspaceUsageAction
{
    /** Projects listed; the totals count all of them. */
    public const MAX_PROJECTS = 100;

    public function __construct(private readonly UsageJournal $journal) {}

    public function handle(Workspace $workspace, UsagePeriodData $period): UsageReportData
    {
        $journal = $this->journal->read($period);
        $counted = array_keys(array_filter($journal, static fn (array $day): bool => $day['state']->isCounted()));
        $rows = WorkspaceUsageDay::query()->where('workspace_id', $workspace->id)->whereIn('day', $counted)->get()->keyBy('day');
        $sampled = $this->sampledHours($workspace, $period);
        $days = [];

        foreach ($journal as $date => ['state' => $state, 'entry' => $entry]) {
            if (! $state->isCounted() || $entry === null) {
                $days[] = new UsageReportDayData($date, $state);

                continue;
            }

            $days[] = new UsageReportDayData(
                $date,
                $state,
                $entry->computed_at,
                ComputeUsageData::ofDay($rows->get($date)),
                $this->storage($entry, $rows->get($date), $sampled[$date] ?? []),
            );
        }

        return new UsageReportData(
            $workspace->id,
            $period,
            $days,
            $this->projects($workspace, $counted),
            $this->projectDays($workspace, $counted)->distinct()->count('project_id'),
        );
    }

    /**
     * Hourly samples with a known size, by day and kind. A kind without an
     * entry was not there that day; the daily rows store 0 for that and for
     * a size nobody knew alike.
     *
     * @return array<string, array<string, int>>
     */
    private function sampledHours(Workspace $workspace, UsagePeriodData $period): array
    {
        // WIB is a fixed offset (TimeRangeData::UTC_OFFSET_HOURS).
        $day = DB::getDriverName() === 'pgsql'
            ? "to_char(hour at time zone '".TimeRangeData::TIMEZONE."', 'YYYY-MM-DD')"
            : "strftime('%Y-%m-%d', hour, '+7 hours')";
        $hours = [];
        $rows = WorkspaceStorageSample::query()
            ->where('workspace_id', $workspace->id)
            ->where('hour', '>=', $period->from->start)
            ->where('hour', '<', $period->to->end)
            ->groupByRaw("kind, {$day}")
            ->toBase()
            ->selectRaw("kind, {$day} as day, count(bytes) as known")
            ->get();

        foreach ($rows as $row) {
            $hours[(string) $row->day][(string) $row->kind] = (int) $row->known;
        }

        return $hours;
    }

    /** @param  array<string, int>  $sampled  Known hours by kind. */
    private function storage(MeteredDay $entry, ?WorkspaceUsageDay $row, array $sampled): StorageUsageData
    {
        $coverage = $row === null ? UsageRatio::share($entry->storage_hours / UsageDay::HOURS) : $row->storage_coverage_ratio;
        $seen = static fn (UsageStorageKind $kind): bool => $row !== null && isset($sampled[$kind->value]);
        $known = static fn (UsageStorageKind $kind, ?int $figure): ?int => ($sampled[$kind->value] ?? 0) > 0 ? $figure : null;

        return new StorageUsageData(
            $coverage,
            UsagePolicy::isComplete($coverage) === false ? 1 : 0,
            $seen(UsageStorageKind::Database) ? new StoredBytesData(
                $known(UsageStorageKind::Database, $row?->database_bytes_max),
                $known(UsageStorageKind::Database, $row?->database_byte_hours),
            ) : null,
            $seen(UsageStorageKind::Bucket) ? new StoredBytesData(
                $known(UsageStorageKind::Bucket, $row?->bucket_bytes_max),
                $known(UsageStorageKind::Bucket, $row?->bucket_byte_hours),
            ) : null,
            $seen(UsageStorageKind::ValkeyReserved) || $seen(UsageStorageKind::ValkeyUsed) ? new StoredBytesData(
                $known(UsageStorageKind::ValkeyUsed, $row?->valkey_used_bytes_max),
                $known(UsageStorageKind::ValkeyReserved, $row?->valkey_reserved_byte_hours),
            ) : null,
        );
    }

    /**
     * A name is read only from a project that is still this workspace's. One
     * that moved belongs to people who may not be members here, and one that
     * was purged has no name any more; both read as gone.
     *
     * @param  list<string>  $days
     * @return list<UsageReportProjectData>
     */
    private function projects(Workspace $workspace, array $days): array
    {
        $rows = $this->projectDays($workspace, $days)
            ->groupBy('project_id')
            ->toBase()
            ->selectRaw(<<<'SQL'
                project_id,
                sum(web_container_minutes) as web_container_minutes,
                sum(worker_container_minutes) as worker_container_minutes,
                sum(job_seconds) as job_seconds,
                sum(build_seconds) as build_seconds,
                sum(memory_mb_minutes) as memory_mb_minutes,
                sum(cpu_core_minutes) as cpu_core_minutes,
                min(coverage_ratio) as coverage_ratio,
                sum(case when coverage_ratio < ? then 1 else 0 end) as incomplete_days
                SQL, [UsagePolicy::MIN_COVERAGE])
            ->orderByRaw('sum(web_container_minutes) + sum(worker_container_minutes) desc')
            ->orderBy('project_id')
            ->limit(self::MAX_PROJECTS)
            ->get();
        $projects = Project::withTrashed()
            ->where('workspace_id', $workspace->id)
            ->whereKey($rows->pluck('project_id')->all())
            ->get(['id', 'name', 'slug', 'deleted_at'])
            ->keyBy('id');

        return array_values($rows->map(static function (object $row) use ($projects): UsageReportProjectData {
            $project = $projects->get((string) $row->project_id);

            return new UsageReportProjectData(
                (string) $row->project_id,
                match (true) {
                    $project === null => UsageProjectState::Gone,
                    $project->trashed() => UsageProjectState::Deleted,
                    default => UsageProjectState::Present,
                },
                $project?->name,
                $project?->slug,
                new ComputeUsageData(
                    (int) $row->web_container_minutes,
                    (int) $row->worker_container_minutes,
                    (int) $row->job_seconds,
                    (int) $row->build_seconds,
                    (int) $row->memory_mb_minutes,
                    round((float) $row->cpu_core_minutes, 4),
                    $row->coverage_ratio === null ? null : (float) $row->coverage_ratio,
                    (int) $row->incomplete_days,
                ),
            );
        })->all());
    }

    /**
     * @param  list<string>  $days
     * @return Builder<ProjectUsageDay>
     */
    private function projectDays(Workspace $workspace, array $days): Builder
    {
        return ProjectUsageDay::query()->where('workspace_id', $workspace->id)->whereIn('day', $days);
    }
}
