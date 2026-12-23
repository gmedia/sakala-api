<?php

declare(strict_types=1);

namespace App\Actions\Usage;

use App\Actions\Project\MoveProjectToWorkspaceAction;
use App\Data\Usage\DayUsageData;
use App\Data\Usage\ProjectUsageData;
use App\Enums\UsageDayStatus;
use App\Enums\UsageReconciliationStatus;
use App\Enums\UsageStorageKind;
use App\Models\AgentNodeCapacityHour;
use App\Models\AuditEvent;
use App\Models\MeteredDay;
use App\Models\Project;
use App\Models\ProjectUsageDay;
use App\Models\UsageReconciliation;
use App\Models\WorkspaceStorageSample;
use App\Models\WorkspaceUsageDay;
use App\Services\Usage\DayUsageCollector;
use App\Services\Usage\UsagePolicy;
use App\Services\Usage\UsageReconciler;
use App\Support\Database\TransactionRetry;
use App\Support\Usage\UsageDay;
use App\Support\Usage\UsageRatio;
use App\Support\Usage\WorkspaceRows;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Writes one WIB day of usage from its sources, all of it or nothing, and
 * closes it once it is old enough (docs/USAGE_METERING.md).
 *
 * The day's journal row is locked first, so a second run of the same day
 * waits and then sees what the first one did. Running again gives the same
 * rows. A closed or missed day is never written again.
 *
 * A project row is replaced when its sources are there and kept when they are
 * not: a project purged since the last run keeps its day.
 */
final class MeterUsageDayAction
{
    /** Room for the prune of hourly rows that may run while a day is read. */
    private const PRUNE_MARGIN_HOURS = 1;

    public function __construct(
        private readonly DayUsageCollector $collector,
        private readonly UsageReconciler $reconciler,
    ) {}

    /** With `$force` a day that was already metered today, and is still open, is metered again. */
    public function handle(UsageDay $day, bool $force = false): MeteredDay
    {
        return DB::transaction(function () use ($day, $force): MeteredDay {
            $now = CarbonImmutable::now()->utc();
            $isNew = MeteredDay::query()->insertOrIgnore([
                'day' => $day->date,
                'status' => UsageDayStatus::Metered->value,
                'storage_hours' => 0,
                'computed_at' => (new MeteredDay)->fromDateTime($now),
            ]) === 1;
            /** @var MeteredDay $journal */
            $journal = MeteredDay::query()->whereKey($day->date)->lockForUpdate()->firstOrFail();

            if ($journal->status->isFinal()) {
                return $journal;
            }

            if (! $isNew && ! $force && $journal->computed_at->greaterThanOrEqualTo(UsageDay::containing($now)->start)) {
                return $journal;
            }

            if (! $this->sourcesAreKept($day, $now)) {
                // What an earlier run counted is the best there will be.
                return $this->finish($journal, $isNew ? UsageDayStatus::Missed : UsageDayStatus::Closed, $now);
            }

            $storageHours = $this->storageHours($day);

            if ($isNew && $storageHours === 0 && $day->end->lessThanOrEqualTo($now) && ! $this->wasCollected($day)) {
                return $this->finish($journal, UsageDayStatus::Missed, $now);
            }

            $usage = $this->collector->collect($day, $now);
            // Projects are read after every source. A purge deletes a project
            // and its sources in one commit, so a project that is still here
            // had all of them when they were read.
            $this->storeProjects($day, $usage, $now);
            $this->storeWorkspaces($day, $storageHours, $now);
            $this->storeReconciliation($day, $usage);

            $journal->update(['storage_hours' => $storageHours, 'computed_at' => $now]);

            return $day->addDays(UsagePolicy::CLOSES_AFTER_DAYS)->start->lessThanOrEqualTo($now)
                ? $this->finish($journal, UsageDayStatus::Closed, $now)
                : $journal;
        }, TransactionRetry::ATTEMPTS);
    }

    private function finish(MeteredDay $journal, UsageDayStatus $status, CarbonImmutable $now): MeteredDay
    {
        $journal->update(['status' => $status, 'closed_at' => $now]);

        return $journal;
    }

    /** Whether no hourly metric row of the day can have been pruned. */
    private function sourcesAreKept(UsageDay $day, CarbonImmutable $now): bool
    {
        return $day->start->greaterThan($now
            ->subDays((int) config('sakala.metrics.hourly_retention_days'))
            ->addHours(self::PRUNE_MARGIN_HOURS));
    }

    /** False for a day on which metering was off: nothing was asked for, so nothing may be counted afterwards. */
    private function wasCollected(UsageDay $day): bool
    {
        return AgentNodeCapacityHour::query()->where('hour', '>=', $day->start)->where('hour', '<', $day->end)->exists();
    }

    private function storageHours(UsageDay $day): int
    {
        return DB::table('usage_storage_snapshots')->where('hour', '>=', $day->start)->where('hour', '<', $day->end)->count();
    }

    private function storeProjects(UsageDay $day, DayUsageData $usage, CarbonImmutable $now): void
    {
        $model = new ProjectUsageDay;
        $owners = $this->ownersAtEndOf($day, $usage);
        $existing = WorkspaceRows::lockExisting(array_values($owners));
        $rows = [];

        foreach ($owners as $projectId => $workspaceId) {
            if (! isset($existing[$workspaceId])) {
                continue;
            }

            $project = $usage->project((string) $projectId);
            $rows[] = [
                'project_id' => (string) $projectId,
                'workspace_id' => $workspaceId,
                'day' => $day->date,
                'web_container_minutes' => $project->webContainerMinutes,
                'worker_container_minutes' => $project->workerContainerMinutes,
                'job_seconds' => $project->jobSeconds,
                'build_seconds' => $project->buildSeconds,
                'memory_mb_minutes' => $project->memoryMbMinutes,
                'cpu_core_minutes' => round($project->cpuCoreMinutes, 4),
                'coverage_ratio' => $this->coverage($project, $usage),
                'computed_at' => $model->fromDateTime($now),
            ];
        }

        foreach (array_chunk($rows, WorkspaceRows::BATCH_SIZE) as $chunk) {
            ProjectUsageDay::query()->upsert($chunk, ProjectUsageDay::UNIQUE_BY);
        }
    }

    /**
     * Workspace per project at the end of the day: today's owner, unless the
     * project moved since, in which case the first move after the day says
     * who had it. The whole day goes to that one workspace. Left out are
     * projects that are purged or ownerless, and those deleted before the day
     * that used nothing in it.
     *
     * @return array<string, string>
     */
    private function ownersAtEndOf(UsageDay $day, DayUsageData $usage): array
    {
        $owners = [];

        foreach (array_chunk(array_keys($usage->projects()), WorkspaceRows::BATCH_SIZE) as $ids) {
            $projects = Project::withTrashed()->whereKey($ids)->get(['id', 'workspace_id', 'deleted_at']);
            $moves = AuditEvent::query()
                ->where('action', MoveProjectToWorkspaceAction::AUDIT_ACTION)
                ->where('subject_type', Project::class)
                ->whereIn('subject_id', $ids)
                ->where('created_at', '>=', $day->end)
                ->orderByDesc('id')
                ->get(['subject_id', 'metadata'])
                // The last one per key wins, which is the earliest move.
                ->keyBy('subject_id');

            foreach ($projects as $project) {
                $deletedBefore = $project->deleted_at !== null && $project->deleted_at->lessThan($day->start);

                if ($deletedBefore && $usage->project($project->id)->isUnused()) {
                    continue;
                }

                $movedFrom = $moves->get($project->id)?->metadata['from_workspace_id'] ?? null;
                $owner = is_string($movedFrom) ? $movedFrom : $project->workspace_id;

                if ($owner !== null) {
                    $owners[$project->id] = $owner;
                }
            }
        }

        return $owners;
    }

    /** The least-seen node decides, less the hours whose minutes are unknown. */
    private function coverage(ProjectUsageData $project, DayUsageData $usage): ?float
    {
        if ($project->nodes === []) {
            return null;
        }

        $seen = min(array_map(
            static fn (string $nodeId): float => $usage->node($nodeId)->sampledMinutes / UsageDay::MINUTES,
            array_map('strval', array_keys($project->nodes)),
        ));

        return UsageRatio::share($seen - $project->unknownHours / UsageDay::HOURS);
    }

    /**
     * Rebuilt whole from the stored project days, purged projects included,
     * and the storage samples, so a workspace a project left keeps no stale
     * sum.
     */
    private function storeWorkspaces(UsageDay $day, int $storageHours, CarbonImmutable $now): void
    {
        $projects = ProjectUsageDay::query()->where('day', $day->date)->orderBy('project_id')->get()->groupBy('workspace_id');
        $samples = WorkspaceStorageSample::query()
            ->where('hour', '>=', $day->start)
            ->where('hour', '<', $day->end)
            ->get()
            ->groupBy('workspace_id');
        $existing = WorkspaceRows::lockExisting([...$projects->keys()->map(strval(...))->all(), ...$samples->keys()->map(strval(...))->all()]);
        $computedAt = (new WorkspaceUsageDay)->fromDateTime($now);
        $rows = [];

        foreach (array_keys($existing) as $workspaceId) {
            $days = $projects->get($workspaceId) ?? collect();
            $stored = $samples->get($workspaceId) ?? collect();
            $of = static fn (UsageStorageKind $kind) => $stored->where('kind', $kind);
            $unknownHours = $stored->whereNull('bytes')->unique(static fn (WorkspaceStorageSample $sample): int => $sample->hour->getTimestamp())->count();

            $rows[] = [
                'workspace_id' => $workspaceId,
                'day' => $day->date,
                'web_container_minutes' => (int) $days->sum('web_container_minutes'),
                'worker_container_minutes' => (int) $days->sum('worker_container_minutes'),
                'job_seconds' => (int) $days->sum('job_seconds'),
                'build_seconds' => (int) $days->sum('build_seconds'),
                'memory_mb_minutes' => (int) $days->sum('memory_mb_minutes'),
                'cpu_core_minutes' => round((float) $days->sum('cpu_core_minutes'), 4),
                'coverage_ratio' => $days->whereNotNull('coverage_ratio')->min('coverage_ratio'),
                'database_bytes_max' => (int) $of(UsageStorageKind::Database)->max('bytes'),
                'database_byte_hours' => (int) $of(UsageStorageKind::Database)->sum('bytes'),
                'bucket_bytes_max' => (int) $of(UsageStorageKind::Bucket)->max('bytes'),
                'bucket_byte_hours' => (int) $of(UsageStorageKind::Bucket)->sum('bytes'),
                'valkey_used_bytes_max' => (int) $of(UsageStorageKind::ValkeyUsed)->max('bytes'),
                'valkey_reserved_byte_hours' => (int) $of(UsageStorageKind::ValkeyReserved)->sum('bytes'),
                'storage_coverage_ratio' => UsageRatio::share(($storageHours - $unknownHours) / UsageDay::HOURS),
                'computed_at' => $computedAt,
            ];
        }

        WorkspaceUsageDay::query()->where('day', $day->date)->delete();

        foreach (array_chunk($rows, WorkspaceRows::BATCH_SIZE) as $chunk) {
            WorkspaceUsageDay::query()->insert($chunk);
        }
    }

    private function storeReconciliation(UsageDay $day, DayUsageData $usage): void
    {
        $rows = $this->reconciler->compare($day, $usage);

        UsageReconciliation::query()->where('day', $day->date)->delete();

        foreach (array_chunk($rows, WorkspaceRows::BATCH_SIZE) as $chunk) {
            UsageReconciliation::query()->insert(array_map(static fn (array $row): array => ['day' => $day->date, ...$row], $chunk));
        }

        $over = array_values(array_filter($rows, static fn (array $row): bool => $row['status'] === UsageReconciliationStatus::Over->value));

        if ($over !== []) {
            Log::warning('Metered usage differs from what the node showed by more than the accepted variance.', [
                'day' => $day->date,
                'nodes' => array_map(static fn (array $row): string => "{$row['agent_node_id']}:{$row['metric']}", $over),
            ]);
        }
    }
}
