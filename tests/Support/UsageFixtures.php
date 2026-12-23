<?php

declare(strict_types=1);

use App\Actions\Agent\HeartbeatAgentAction;
use App\Data\Agent\AgentHeartbeatData;
use App\Data\Agent\BucketSizesData;
use App\Data\Agent\DatabaseSizesData;
use App\Data\Agent\WorkloadMetricsData;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\AgentNodeStatus;
use App\Enums\UsageDayStatus;
use App\Enums\UsageStorageKind;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\AgentNodeCapacityHour;
use App\Models\Deployment;
use App\Models\MeteredDay;
use App\Models\Project;
use App\Models\ProjectUsageDay;
use App\Models\Workspace;
use App\Models\WorkspaceStorageSample;
use App\Models\WorkspaceUsageDay;
use App\Support\Usage\UsageDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The WIB day most usage tests meter: 21 December 17.00 to 22 December 17.00 UTC. */
const USAGE_DAY = '2026-12-22';

/** 00.30 WIB on the day after USAGE_DAY. */
const USAGE_NIGHT = '2026-12-22 17:30:00';

/** One heartbeat of `$node` at the current time, through the real action. */
function usageHeartbeat(AgentNode $node, ?int $active = 1, ?WorkloadMetricsData $metrics = null, ?DatabaseSizesData $databases = null, ?BucketSizesData $buckets = null): void
{
    app(HeartbeatAgentAction::class)->handle($node, new AgentHeartbeatData(
        hostname: 'runtime-01',
        runtimeNetwork: 'sakala-runtime',
        capabilities: ['docker-runtime'],
        metadata: ['workloads' => ['active' => $active]],
        status: AgentNodeStatus::Ready,
        protocolVersion: 4,
        sentAt: CarbonImmutable::now(),
        workloadMetrics: $metrics,
        databaseSizes: $databases,
        bucketSizes: $buckets,
    ));
}

/**
 * Every hour of a WIB day with the node in contact, running `$active`
 * containers and sampling every minute, unless overridden.
 *
 * @param  array<string, mixed>  $overrides
 * @param  list<int>  $silentHours  Hours after the start of the day without a row.
 */
function usageCapacityDay(AgentNode $node, string $date = USAGE_DAY, int $active = 1, array $overrides = [], array $silentHours = []): void
{
    $start = UsageDay::fromDate($date)->start;

    for ($hour = 0; $hour < 24; $hour++) {
        if (in_array($hour, $silentHours, true)) {
            continue;
        }

        AgentNodeCapacityHour::query()->create([
            'agent_node_id' => $node->id,
            'hour' => $start->addHours($hour),
            'heartbeat_count' => 360,
            'covered_seconds' => 3600,
            'active_workload_seconds' => $active * 3600,
            'sampled_minutes' => 60,
            'last_sampled_minute' => $start->addHours($hour)->addMinutes(59),
            'metrics_rolled_up_at' => $start->addHours($hour + 1),
            ...$overrides,
        ]);
    }
}

/** A project live on `$node` since well before USAGE_DAY. @return array{Project, Deployment} */
function usageProject(AgentNode $node, ?Workspace $workspace = null, array $deployment = []): array
{
    [$project, $live] = idleSleepProject($node, deploymentOverrides: [
        'started_at' => CarbonImmutable::parse('2026-12-10 00:00:00', 'UTC'),
        'finished_at' => CarbonImmutable::parse('2026-12-10 00:05:00', 'UTC'),
        ...$deployment,
    ]);

    if ($workspace !== null) {
        $project->update(['workspace_id' => $workspace->id]);
    }

    return [$project->fresh(), $live];
}

/** A finished RunJob of `$project`, claimed and ended at these UTC times. */
function usageJob(Project $project, AgentNode $node, string $claimedAt, ?string $completedAt, array $overrides = []): AgentCommand
{
    return AgentCommand::factory()->create([
        'project_id' => $project->id,
        'agent_node_id' => $node->id,
        'type' => AgentCommandType::RunJob,
        'status' => $completedAt === null ? AgentCommandStatus::Running : AgentCommandStatus::Succeeded,
        'claimed_at' => CarbonImmutable::parse($claimedAt, 'UTC'),
        'completed_at' => $completedAt === null ? null : CarbonImmutable::parse($completedAt, 'UTC'),
        ...$overrides,
    ]);
}

/** Rows of a usage table without their IDs and computation time, to compare two runs. */
function usageRows(string $table): array
{
    return DB::table($table)->get()
        ->map(static fn (object $row): array => array_diff_key((array) $row, ['id' => true, 'computed_at' => true]))
        ->sortBy(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR))
        ->values()
        ->all();
}

/** A journal row of a WIB day, counted in the night after it unless `$computedAt` says otherwise. */
function usageJournalDay(string $day, UsageDayStatus $status = UsageDayStatus::Closed, int $storageHours = 24, ?string $computedAt = null): MeteredDay
{
    return MeteredDay::query()->create([
        'day' => $day,
        'status' => $status,
        'storage_hours' => $storageHours,
        'computed_at' => $computedAt === null ? UsageDay::fromDate($day)->end->addMinutes(30) : CarbonImmutable::parse($computedAt, 'UTC'),
        'closed_at' => $status->isFinal() ? UsageDay::fromDate($day)->end->addDays(2) : null,
    ]);
}

/** What usage:meter stores for one project and day. */
function projectUsageRow(Workspace $workspace, string $projectId, string $day, array $overrides = []): ProjectUsageDay
{
    return ProjectUsageDay::query()->create([
        'project_id' => $projectId,
        'workspace_id' => $workspace->id,
        'day' => $day,
        'web_container_minutes' => 0,
        'worker_container_minutes' => 0,
        'job_seconds' => 0,
        'build_seconds' => 0,
        'memory_mb_minutes' => 0,
        'cpu_core_minutes' => 0,
        'coverage_ratio' => null,
        'computed_at' => UsageDay::fromDate($day)->end->addMinutes(30),
        ...$overrides,
    ]);
}

/** What usage:meter stores for one workspace and day. */
function workspaceUsageRow(Workspace $workspace, string $day, array $overrides = []): WorkspaceUsageDay
{
    return WorkspaceUsageDay::query()->create([
        'workspace_id' => $workspace->id,
        'day' => $day,
        'web_container_minutes' => 0,
        'worker_container_minutes' => 0,
        'job_seconds' => 0,
        'build_seconds' => 0,
        'memory_mb_minutes' => 0,
        'cpu_core_minutes' => 0,
        'coverage_ratio' => null,
        'database_bytes_max' => 0,
        'database_byte_hours' => 0,
        'bucket_bytes_max' => 0,
        'bucket_byte_hours' => 0,
        'valkey_used_bytes_max' => 0,
        'valkey_reserved_byte_hours' => 0,
        'storage_coverage_ratio' => 1,
        'computed_at' => UsageDay::fromDate($day)->end->addMinutes(30),
        ...$overrides,
    ]);
}

/** An hourly storage sample at an hour of the WIB day. */
function usageStorageSample(Workspace $workspace, UsageStorageKind $kind, string $day, int $hour, ?int $bytes): void
{
    WorkspaceStorageSample::query()->create([
        'workspace_id' => $workspace->id,
        'kind' => $kind,
        'hour' => UsageDay::fromDate($day)->start->addHours($hour),
        'bytes' => $bytes,
    ]);
}
