<?php

declare(strict_types=1);

use App\Actions\Auth\DeleteAccountAction;
use App\Actions\Project\DeleteProjectAction;
use App\Actions\Project\MoveProjectToWorkspaceAction;
use App\Actions\Project\PurgeDeletedProjectsAction;
use App\Actions\Usage\MeterUsageAction;
use App\Actions\Usage\MeterUsageDayAction;
use App\Actions\Usage\PruneUsageAction;
use App\Enums\AgentCommandReportKind;
use App\Enums\AgentCommandStatus;
use App\Enums\DeploymentEventLevel;
use App\Enums\DeploymentStatus;
use App\Enums\ServingMode;
use App\Enums\UsageDayStatus;
use App\Enums\UsageReconciliationMetric;
use App\Enums\UsageReconciliationStatus;
use App\Enums\UsageStorageKind;
use App\Models\AgentNode;
use App\Models\AgentNodeCapacityHour;
use App\Models\AgentNodeStorageSample;
use App\Models\ClassroomEnrollment;
use App\Models\Deployment;
use App\Models\DeploymentEvent;
use App\Models\MeteredDay;
use App\Models\Project;
use App\Models\ProjectMetricHour;
use App\Models\ProjectUsageDay;
use App\Models\ScheduleRun;
use App\Models\UsageReconciliation;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceStorageSample;
use App\Models\WorkspaceUsageDay;
use App\Support\Usage\UsageDay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const USAGE_TABLES = ['project_usage_days', 'workspace_usage_days', 'usage_reconciliations'];

beforeEach(function (): void {
    config(['sakala.usage_metering.enabled' => true, 'sakala.metrics.hourly_retention_days' => 30]);
    Notification::fake();
    Queue::fake();
    Http::fake();
    $this->travelTo(CarbonImmutable::parse(USAGE_NIGHT, 'UTC'));
    $this->node = idleSleepNode();
});

/** Meter the days that need it, all without a failure. */
function meterUsage(): void
{
    expect(app(MeterUsageAction::class)->handle()['failed'])->toBe(0);
}

function usageDayOf(Project $project, string $day = USAGE_DAY): ProjectUsageDay
{
    return ProjectUsageDay::query()->where('project_id', $project->id)->where('day', $day)->sole();
}

function usageCheck(AgentNode $node, UsageReconciliationMetric $metric, string $day = USAGE_DAY): UsageReconciliation
{
    return UsageReconciliation::query()->where('agent_node_id', $node->id)->where('metric', $metric)->where('day', $day)->sole();
}

test('web, worker, job, and build time of a WIB day are kept apart', function (): void {
    [$project, $deployment] = usageProject($this->node);
    usageCapacityDay($this->node);
    // The day is 21 December 17.00 to 22 December 17.00 UTC.
    metricHourRow($deployment, '2026-12-21 16:00:00', ['active_minutes' => 59]);
    metricHourRow($deployment, '2026-12-21 17:00:00', ['active_minutes' => 10, 'memory_limit_bytes' => 256 * 1048576]);
    metricHourRow($deployment, '2026-12-22 16:00:00', ['active_minutes' => 20, 'memory_limit_bytes' => null]);
    metricHourRow($deployment, '2026-12-22 16:00:00', ['active_minutes' => 30, 'process' => 'queue', 'replica' => 1, 'memory_limit_bytes' => 128 * 1048576]);
    metricHourRow($deployment, '2026-12-22 17:00:00', ['active_minutes' => 58]);
    usageJob($project, $this->node, '2026-12-21 16:59:00', '2026-12-21 17:01:30');
    usageJob($project, $this->node, '2026-12-22 16:59:50', '2026-12-22 17:00:20');
    Deployment::factory()->for($project)->create([
        'agent_node_id' => $this->node->id,
        'sequence' => 2,
        'status' => DeploymentStatus::Failed,
        'build_started_at' => '2026-12-21 16:59:00',
        'build_finished_at' => '2026-12-21 17:02:00',
    ]);

    meterUsage();

    expect(usageDayOf($project))
        ->workspace_id->toBe($project->workspace_id)
        ->web_container_minutes->toBe(30)
        ->worker_container_minutes->toBe(30)
        ->job_seconds->toBe(90 + 10)
        ->build_seconds->toBe(120)
        ->memory_mb_minutes->toBe(10 * 256 + 30 * 128)
        // 10 % of one core: 600 over 60 samples.
        ->cpu_core_minutes->toBe(6.0)
        ->coverage_ratio->toBe(1.0)
        ->and(WorkspaceUsageDay::query()->sole())
        ->web_container_minutes->toBe(30)
        ->worker_container_minutes->toBe(30)
        ->job_seconds->toBe(100)
        ->build_seconds->toBe(120)
        ->coverage_ratio->toBe(1.0);
});

test('a frequent schedule and a deleted one keep their job time', function (): void {
    enableWorkersAndSchedules();
    config(['sakala.schedules.runs_kept' => 1]);
    [$project] = usageProject($this->node);
    usageCapacityDay($this->node);
    $schedule = scheduleFor($project);
    $command = usageJob($project, $this->node, '2026-12-22 10:00:00', null, ['status' => AgentCommandStatus::Cancelled, 'updated_at' => '2026-12-22 12:00:00']);
    ScheduleRun::factory()->create(['schedule_id' => $schedule->id, 'project_id' => $project->id, 'agent_command_id' => $command->id, 'started_at' => '2026-12-22 10:00:00', 'finished_at' => '2026-12-22 10:00:40']);
    usageJob($project, $this->node, '2026-12-22 11:00:00', '2026-12-22 11:00:20');

    meterUsage();
    expect(usageDayOf($project)->job_seconds)->toBe(60);

    DB::table('agent_commands')->where('id', $command->id)->update(['updated_at' => '2026-12-22 10:00:41']);
    $schedule->delete();
    $this->travel(1)->days();
    meterUsage();

    expect(ScheduleRun::query()->count())->toBe(0)->and(usageDayOf($project)->job_seconds)->toBe(61);
});

test('a static site without a container uses zero minutes and has no coverage to miss', function (): void {
    [$project] = usageProject($this->node, deployment: ['serving_mode' => ServingMode::Files, 'build_started_at' => '2026-12-22 01:00:00', 'build_finished_at' => '2026-12-22 01:00:30', 'finished_at' => '2026-12-22 01:01:00']);
    usageCapacityDay($this->node, active: 0);

    meterUsage();

    expect(usageDayOf($project))
        ->web_container_minutes->toBe(0)
        ->worker_container_minutes->toBe(0)
        ->build_seconds->toBe(30)
        ->coverage_ratio->toBeNull();
});

test('running a day again gives the same rows, and a late sample is added until the day closes', function (): void {
    [$project, $deployment] = usageProject($this->node);
    usageCapacityDay($this->node);
    $row = metricHourRow($deployment, '2026-12-22 10:00:00', ['active_minutes' => 30]);
    WorkspaceStorageSample::query()->create(['workspace_id' => $project->workspace_id, 'kind' => UsageStorageKind::Database, 'hour' => '2026-12-22 10:00:00', 'bytes' => 5]);
    $day = UsageDay::fromDate(USAGE_DAY);

    meterUsage();
    $first = array_map(usageRows(...), USAGE_TABLES);
    app(MeterUsageDayAction::class)->handle($day, force: true);
    expect(array_map(usageRows(...), USAGE_TABLES))->toBe($first);

    // Not again within the same WIB day, but the next night picks it up.
    $row->update(['active_minutes' => 31]);
    meterUsage();
    expect(usageDayOf($project)->web_container_minutes)->toBe(30);
    $this->travel(1)->days();
    meterUsage();
    expect(usageDayOf($project)->web_container_minutes)->toBe(31)
        ->and(MeteredDay::query()->find(USAGE_DAY)->status)->toBe(UsageDayStatus::Metered);

    // D-3 closes with what it has then, and never changes again.
    $this->travel(1)->days();
    meterUsage();
    expect(MeteredDay::query()->find(USAGE_DAY))->status->toBe(UsageDayStatus::Closed)->closed_at->not->toBeNull();
    $row->update(['active_minutes' => 60]);
    app(MeterUsageDayAction::class)->handle($day, force: true);
    expect(usageDayOf($project)->web_container_minutes)->toBe(31);
});

test('missed nights are caught up from the first collected day', function (): void {
    [$project, $deployment] = usageProject($this->node);
    // Metrics from before metering was turned on are never counted.
    metricHourRow($deployment, '2026-12-20 10:00:00');
    foreach (['2026-12-22', '2026-12-23', '2026-12-24', '2026-12-25'] as $date) {
        usageCapacityDay($this->node, $date);
        metricHourRow($deployment, "{$date} 10:00:00");
    }

    $this->travelTo(CarbonImmutable::parse('2026-12-25 20:00:00', 'UTC'));
    meterUsage();

    expect(ProjectUsageDay::query()->orderBy('day')->pluck('web_container_minutes', 'day')->all())->toBe([
        '2026-12-22' => 60, '2026-12-23' => 60, '2026-12-24' => 60, '2026-12-25' => 60,
    ])->and(MeteredDay::query()->orderBy('day')->get()->map->status->all())->toBe([
        UsageDayStatus::Closed, UsageDayStatus::Closed, UsageDayStatus::Metered, UsageDayStatus::Metered,
    ]);
});

test('a day that was not collected, or whose sources are pruned, is missed and not zero', function (): void {
    [, $deployment] = usageProject($this->node);
    usageCapacityDay($this->node);
    // Metering was off on the 23rd, though metrics kept coming.
    metricHourRow($deployment, '2026-12-23 10:00:00');
    usageCapacityDay($this->node, '2026-12-24');

    $this->travelTo(CarbonImmutable::parse('2026-12-24 17:30:00', 'UTC'));
    meterUsage();
    expect(MeteredDay::query()->find('2026-12-23')->status)->toBe(UsageDayStatus::Missed)
        ->and(ProjectUsageDay::query()->where('day', '2026-12-23')->exists())->toBeFalse();

    usageCapacityDay($this->node, '2026-12-25');
    $this->travelTo(CarbonImmutable::parse('2027-01-30 17:30:00', 'UTC'));
    meterUsage();

    // The 24th was counted once and closes as it was; the 25th never was.
    expect(MeteredDay::query()->find('2026-12-24')->status)->toBe(UsageDayStatus::Closed)
        ->and(ProjectUsageDay::query()->where('day', '2026-12-24')->exists())->toBeTrue()
        ->and(MeteredDay::query()->find('2026-12-25')->status)->toBe(UsageDayStatus::Missed);
});

test('a day is written whole or not at all', function (): void {
    [, $deployment] = usageProject($this->node);
    usageCapacityDay($this->node);
    metricHourRow($deployment, '2026-12-22 10:00:00');
    DB::statement('ALTER TABLE usage_reconciliations RENAME TO usage_reconciliations_gone');

    expect(app(MeterUsageAction::class)->handle())->toBe(['metered' => 0, 'failed' => 1])
        ->and(MeteredDay::query()->count())->toBe(0)
        ->and(ProjectUsageDay::query()->count())->toBe(0);

    DB::statement('ALTER TABLE usage_reconciliations_gone RENAME TO usage_reconciliations');
    meterUsage();
    expect(ProjectUsageDay::query()->sole()->web_container_minutes)->toBe(60);
});

test('silent hours, sampling slower than a minute, and unknown minutes lower the coverage', function (): void {
    [$project, $deployment] = usageProject($this->node);
    usageCapacityDay($this->node, overrides: ['sampled_minutes' => 50], silentHours: [0, 1]);
    metricHourRow($deployment, '2026-12-22 10:00:00', ['active_minutes' => null]);

    meterUsage();

    // 22 hours of 50 minutes, less one hour whose minutes are unknown.
    expect(usageDayOf($project)->coverage_ratio)->toBe(floor((22 * 50 / 1440 - 1 / 24) * 10000) / 10000)
        ->and(WorkspaceUsageDay::query()->sole()->coverage_ratio)->toBeLessThan(0.95);
});

test('a node that was silent all day gives a row with zero coverage, not no use', function (): void {
    [$project] = usageProject($this->node);
    usageCapacityDay(idleSleepNode(['token_hash' => 'other']));

    meterUsage();

    expect(usageDayOf($project))->web_container_minutes->toBe(0)->coverage_ratio->toBe(0.0)
        ->and(usageCheck($this->node, UsageReconciliationMetric::ContainerMinutes)->status)->toBe(UsageReconciliationStatus::Incomplete);
});

test('a project that changed nodes is judged by the one seen least', function (): void {
    $other = idleSleepNode(['token_hash' => 'other']);
    [$project] = usageProject($this->node);
    Deployment::factory()->for($project)->create(['agent_node_id' => $other->id, 'sequence' => 2, 'status' => DeploymentStatus::Succeeded, 'finished_at' => '2026-12-22 16:00:00']);
    usageCapacityDay($other);

    meterUsage();

    expect(usageDayOf($project)->coverage_ratio)->toBe(0.0);
});

test('hours that never reached the hourly rows count as not seen', function (): void {
    [$project] = usageProject($this->node);
    usageCapacityDay($this->node, overrides: ['metrics_rolled_up_at' => null]);

    meterUsage();

    expect(usageDayOf($project)->coverage_ratio)->toBe(0.0);
});

test('deleting and purging a project changes no past day', function (): void {
    $workspace = teamWorkspace(User::factory()->create());
    [$project, $deployment] = usageProject($this->node, $workspace);
    usageCapacityDay($this->node);
    metricHourRow($deployment, '2026-12-22 10:00:00');
    meterUsage();
    $before = [usageRows('project_usage_days'), usageRows('workspace_usage_days')];

    app(DeleteProjectAction::class)->handle($project);
    DB::table('agent_commands')->update(['status' => AgentCommandStatus::Succeeded->value]);
    Project::withTrashed()->whereKey($project->id)->update(['deleted_at' => now()->subDays(40)]);
    expect(app(PurgeDeletedProjectsAction::class)->handle()->purgedCount)->toBe(1)
        ->and(ProjectMetricHour::query()->count())->toBe(0);
    app(MeterUsageDayAction::class)->handle(UsageDay::fromDate(USAGE_DAY), force: true);

    expect([usageRows('project_usage_days'), usageRows('workspace_usage_days')])->toBe($before);
});

test('a project deleted during the day is still counted', function (): void {
    $workspace = teamWorkspace(User::factory()->create());
    [$project, $deployment] = usageProject($this->node, $workspace);
    usageCapacityDay($this->node);
    metricHourRow($deployment, '2026-12-22 10:00:00');
    $project->delete();
    [$older] = usageProject($this->node, $workspace);
    Project::withTrashed()->whereKey($older->id)->update(['deleted_at' => '2026-12-21 10:00:00']);

    meterUsage();

    expect(ProjectUsageDay::query()->sole())->project_id->toBe($project->id)->web_container_minutes->toBe(60);
});

test('a moved project keeps its days with the workspace that had it, also when the day is metered late', function (): void {
    config(['sakala.learn.enabled' => true]);
    $teacher = User::factory()->create();
    $classroom = learnClassroom($teacher, learnHost($teacher));
    $token = learnJoinToken($teacher, $classroom);
    $participant = User::factory()->create();
    $this->actingAs($participant, 'web')->postJson("/api/v1/app/classroom-invites/{$token}/accept")->assertCreated();
    $seat = Workspace::query()->findOrFail(ClassroomEnrollment::query()->where('user_id', $participant->id)->value('seat_workspace_id'));
    [$project, $deployment] = usageProject($this->node, $seat);

    foreach (['2026-12-22', '2026-12-23', '2026-12-24'] as $date) {
        usageCapacityDay($this->node, $date);
        metricHourRow($deployment, "{$date} 10:00:00");
    }

    meterUsage();
    expect(usageDayOf($project)->workspace_id)->toBe($seat->id);

    // 23 December 22.00 WIB: the whole 23rd goes to the new owner. The 22nd is
    // metered again after the move, and the 23rd only two days later.
    $this->travelTo(CarbonImmutable::parse('2026-12-23 15:00:00', 'UTC'));
    $personal = app(MoveProjectToWorkspaceAction::class)->handle($participant, $project)->workspace_id;
    $this->travelTo(CarbonImmutable::parse('2026-12-24 17:30:00', 'UTC'));
    meterUsage();

    expect(ProjectUsageDay::query()->orderBy('day')->pluck('workspace_id', 'day')->all())->toBe([
        '2026-12-22' => $seat->id, '2026-12-23' => $personal, '2026-12-24' => $personal,
    ])->and(WorkspaceUsageDay::query()->where('web_container_minutes', 60)->orderBy('day')->pluck('workspace_id')->all())
        ->toBe([$seat->id, $personal, $personal]);
});

test('a day metered while it was running leaves no sum with the workspace the project then left', function (): void {
    $first = teamWorkspace(User::factory()->create());
    $second = teamWorkspace(User::factory()->create());
    [$project, $deployment] = usageProject($this->node, $first);
    usageCapacityDay($this->node);
    metricHourRow($deployment, '2026-12-22 10:00:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-22 12:00:00', 'UTC'));
    app(MeterUsageDayAction::class)->handle(UsageDay::fromDate(USAGE_DAY), force: true);
    $project->update(['workspace_id' => $second->id]);

    $this->travelTo(CarbonImmutable::parse(USAGE_NIGHT, 'UTC'));
    meterUsage();

    expect(WorkspaceUsageDay::query()->sole())->workspace_id->toBe($second->id)->web_container_minutes->toBe(60);
});

test('deleting an account deletes the usage of its workspace, and what is metered later stays out', function (): void {
    $user = User::factory()->create();
    [$project, $deployment] = usageProject($this->node, $user->personalWorkspace()->first() ?? Workspace::query()->findOrFail(Project::factory()->for($user)->create()->workspace_id));
    usageCapacityDay($this->node);
    metricHourRow($deployment, '2026-12-22 10:00:00');
    WorkspaceStorageSample::query()->create(['workspace_id' => $project->workspace_id, 'kind' => UsageStorageKind::Bucket, 'hour' => '2026-12-22 10:00:00', 'bytes' => 5]);
    meterUsage();
    expect(ProjectUsageDay::query()->count())->toBeGreaterThan(0);

    app(DeleteAccountAction::class)->handle($user->fresh());
    app(MeterUsageDayAction::class)->handle(UsageDay::fromDate(USAGE_DAY), force: true);

    expect(ProjectUsageDay::query()->count())->toBe(0)
        ->and(WorkspaceUsageDay::query()->count())->toBe(0)
        ->and(WorkspaceStorageSample::query()->count())->toBe(0)
        // The node side stays whole: it names no project and no workspace.
        ->and(usageCheck($this->node, UsageReconciliationMetric::ContainerMinutes)->metered)->toBe(60.0);
});

test('storage of a day is the largest sample and the sum over its hours', function (): void {
    $workspace = teamWorkspace(User::factory()->create());
    $start = UsageDay::fromDate(USAGE_DAY)->start;

    foreach (range(0, 23) as $hour) {
        $at = $start->addHours($hour)->toDateTimeString();
        DB::table('usage_storage_snapshots')->insert(['hour' => $at, 'taken_at' => $at]);
        WorkspaceStorageSample::query()->create(['workspace_id' => $workspace->id, 'kind' => UsageStorageKind::Database, 'hour' => $at, 'bytes' => $hour === 5 ? null : 100 + $hour]);
        WorkspaceStorageSample::query()->create(['workspace_id' => $workspace->id, 'kind' => UsageStorageKind::ValkeyReserved, 'hour' => $at, 'bytes' => 10]);
    }

    usageCapacityDay($this->node, active: 0);
    meterUsage();

    expect(WorkspaceUsageDay::query()->sole())
        ->database_bytes_max->toBe(123)
        ->database_byte_hours->toBe(array_sum(range(100, 123)) - 105)
        ->bucket_byte_hours->toBe(0)
        ->valkey_reserved_byte_hours->toBe(240)
        ->storage_coverage_ratio->toBe(0.9583)
        ->coverage_ratio->toBeNull()
        ->and(MeteredDay::query()->sole()->storage_hours)->toBe(24);
});

test('container minutes are compared with the containers the node ran, less its jobs', function (int $minutesPerHour, UsageReconciliationStatus $status, float $variance): void {
    [$project, $deployment] = usageProject($this->node);
    usageCapacityDay($this->node, overrides: ['active_workload_seconds' => 3600 + 60]);
    foreach (range(0, 23) as $hour) {
        metricHourRow($deployment, UsageDay::fromDate(USAGE_DAY)->start->addHours($hour), ['active_minutes' => $minutesPerHour]);
    }
    usageJob($project, $this->node, '2026-12-22 10:00:00', '2026-12-22 10:24:10', ['result' => ['exit_code' => 0, 'duration_ms' => 1_440_000, 'oom_killed' => false]]);

    meterUsage();

    expect(usageCheck($this->node, UsageReconciliationMetric::ContainerMinutes))
        ->observed->toBe(1440.0)
        ->metered->toBe((float) ($minutesPerHour * 24))
        ->status->toBe($status)
        ->variance_ratio->toBe($variance);
})->with([
    'equal' => [60, UsageReconciliationStatus::Ok, 0.0],
    'one minute an hour' => [59, UsageReconciliationStatus::Ok, 0.0167],
    'two minutes an hour' => [58, UsageReconciliationStatus::Over, 0.0333],
]);

/**
 * Staging on 23 December 2026, 12.00 to 13.00 WIB, for a whole day: one web
 * and one worker container, and a job every minute that is claimed for about
 * 15 seconds (911 an hour) while its container runs for about 6.
 */
function usageDayOfFrequentJobs(AgentNode $node, int $workerMinutesPerHour = 60, int $activeSecondsPerHour = 7574): Project
{
    [$project, $deployment] = usageProject($node);
    usageCapacityDay($node, overrides: ['heartbeat_count' => 288, 'active_workload_seconds' => $activeSecondsPerHour]);
    $start = UsageDay::fromDate(USAGE_DAY)->start;

    foreach (range(0, 23) as $hour) {
        metricHourRow($deployment, $start->addHours($hour), ['active_minutes' => 60]);
        metricHourRow($deployment, $start->addHours($hour), ['active_minutes' => $workerMinutesPerHour, 'process' => 'queue']);
    }

    $command = usageJob($project, $node, $start->toDateTimeString(), $start->toDateTimeString());
    $row = (array) DB::table('agent_commands')->where('id', $command->id)->first();
    $command->delete();

    foreach (range(0, 23) as $hour) {
        DB::table('agent_commands')->insert(array_map(static function (int $minute) use ($row, $start, $hour): array {
            $claimedAt = $start->addHours($hour)->addMinutes($minute);

            return [
                ...$row,
                'id' => (string) Str::uuid7(),
                'idempotency_key' => (string) Str::uuid7(),
                'claimed_at' => $claimedAt->toDateTimeString(),
                // 15 seconds each, 16 for 11 of them: 911 an hour.
                'completed_at' => $claimedAt->addSeconds($minute < 11 ? 16 : 15)->toDateTimeString(),
                'result' => json_encode(['exit_code' => 0, 'duration_ms' => 6_000, 'oom_killed' => false], JSON_THROW_ON_ERROR),
            ];
        }, range(0, 59)));
    }

    return $project;
}

test('a short job every minute does not put a healthy node over the limit', function (): void {
    $project = usageDayOfFrequentJobs($this->node);

    meterUsage();

    // Billed job time stays from claim to finish.
    expect(usageDayOf($project)->job_seconds)->toBe(911 * 24)
        ->and(usageCheck($this->node, UsageReconciliationMetric::ContainerMinutes))
        ->metered->toBe(2880.0)
        ->observed->toBe(2885.6)
        ->observed_margin->toBe(12.38)
        ->variance_ratio->toBe(0.0019)
        ->status->toBe(UsageReconciliationStatus::Ok);
});

test('a real gap in the metered minutes is still over the limit on a node with frequent jobs', function (): void {
    // The worker is missing from the samples for four minutes an hour.
    usageDayOfFrequentJobs($this->node, workerMinutesPerHour: 56);

    meterUsage();

    expect(usageCheck($this->node, UsageReconciliationMetric::ContainerMinutes))
        ->metered->toBe(2784.0)
        ->observed->toBe(2885.6)
        ->status->toBe(UsageReconciliationStatus::Over);
});

test('a job container counts as long as the node says it ran, and by the middle of its range when it does not', function (AgentCommandStatus $status, ?array $finished, float $seconds, float $doubt): void {
    [$project, $deployment] = usageProject($this->node);
    // No heartbeat count, so the margin is the doubt alone.
    usageCapacityDay($this->node, overrides: ['heartbeat_count' => 0]);
    foreach (range(0, 23) as $hour) {
        metricHourRow($deployment, UsageDay::fromDate(USAGE_DAY)->start->addHours($hour), ['active_minutes' => 60]);
    }
    $command = usageJob($project, $this->node, '2026-12-22 10:00:00', null, ['status' => $status, 'failed_at' => '2026-12-22 10:10:00']);
    if ($finished !== null) {
        $command->reports()->create(['sequence' => 1, 'kind' => AgentCommandReportKind::Event, 'level' => DeploymentEventLevel::Info, 'type' => 'job.started', 'message' => 'Job container started.', 'metadata' => ['duration_ms' => 1], 'occurred_at' => now()]);
        $command->reports()->create(['sequence' => 2, 'kind' => AgentCommandReportKind::Event, 'level' => DeploymentEventLevel::Info, 'type' => 'job.finished', 'message' => 'Job container ended.', 'metadata' => $finished, 'occurred_at' => now()]);
    }

    meterUsage();

    expect(usageDayOf($project)->job_seconds)->toBe(600)
        ->and(usageCheck($this->node, UsageReconciliationMetric::ContainerMinutes))
        ->observed->toBe(1440.0 - $seconds / 60)
        ->observed_margin->toBe($doubt / 60)
        ->status->toBe(UsageReconciliationStatus::Ok);
})->with([
    'failed' => [AgentCommandStatus::Failed, ['exit_code' => 1, 'duration_ms' => 540_000, 'oom_killed' => false, 'timed_out' => false], 540.0, 0.0],
    // Killed some time in the last 60 seconds.
    'timed out' => [AgentCommandStatus::Failed, ['exit_code' => null, 'duration_ms' => 540_000, 'oom_killed' => false, 'timed_out' => true], 570.0, 30.0],
    'without a report' => [AgentCommandStatus::Cancelled, null, 300.0, 300.0],
    'longer than the job itself' => [AgentCommandStatus::Failed, ['exit_code' => 1, 'duration_ms' => 9_000_000, 'timed_out' => false], 600.0, 0.0],
]);

test('only the part of a job container in the day is taken off', function (): void {
    [$project] = usageProject($this->node);
    usageCapacityDay($this->node);
    // Half of the job is before midnight WIB, and so is half of its container.
    usageJob($project, $this->node, '2026-12-21 16:55:00', '2026-12-21 17:05:00', ['result' => ['exit_code' => 0, 'duration_ms' => 480_000, 'oom_killed' => false]]);

    meterUsage();

    expect(usageCheck($this->node, UsageReconciliationMetric::ContainerMinutes)->observed)->toBe(1436.0);
});

test('a node that runs little besides jobs is not judged by less than its job counts can show', function (int $activeSecondsPerHour, UsageReconciliationStatus $status): void {
    usageDayOfFrequentJobs($this->node, activeSecondsPerHour: $activeSecondsPerHour);
    // The project slept all day: nothing but jobs ran.
    ProjectMetricHour::query()->update(['active_minutes' => 0]);

    meterUsage();

    expect(usageCheck($this->node, UsageReconciliationMetric::ContainerMinutes))
        ->metered->toBe(0.0)
        // Three times half of a 12.5 second gap, times the root of 1,440 jobs,
        // and 5 jobs in step: 5 gaps are 2.5 seconds more than a minute.
        ->observed_margin->toBe(12.38)
        ->status->toBe($status);
})->with([
    'a few seconds an hour more than the jobs' => [380, UsageReconciliationStatus::Incomplete],
    'a container nobody metered' => [360 + 1200, UsageReconciliationStatus::Over],
]);

test('heartbeats in step with an every-minute schedule prove no small difference', function (int $workerMinutesPerHour, UsageReconciliationStatus $status): void {
    // Every 12 seconds, so each job is met at the same point: all count as 12 seconds, or none at all.
    usageDayOfFrequentJobs($this->node, $workerMinutesPerHour, activeSecondsPerHour: 7200 + 60 * 12);
    AgentNodeCapacityHour::query()->update(['heartbeat_count' => 300]);

    meterUsage();

    expect(usageCheck($this->node, UsageReconciliationMetric::ContainerMinutes))
        ->observed->toBe(3024.0)
        ->observed_margin->toBe(155.38)
        ->status->toBe($status);
})->with([
    'a healthy node' => [60, UsageReconciliationStatus::Incomplete],
    'a worker missing for a sixth of the day' => [50, UsageReconciliationStatus::Over],
]);

test('below 95 % coverage nothing is judged', function (): void {
    [, $deployment] = usageProject($this->node);
    usageCapacityDay($this->node, silentHours: [3, 4]);
    metricHourRow($deployment, '2026-12-22 10:00:00');

    meterUsage();

    expect(usageCheck($this->node, UsageReconciliationMetric::ContainerMinutes))
        ->status->toBe(UsageReconciliationStatus::Incomplete)
        ->coverage_ratio->toBe(0.9166);
});

test('build time is compared with the times the node gave its events', function (string $nodeEnd, UsageReconciliationStatus $status): void {
    [$project] = usageProject($this->node);
    usageCapacityDay($this->node);
    $deployment = Deployment::factory()->for($project)->create([
        'agent_node_id' => $this->node->id, 'sequence' => 2, 'status' => DeploymentStatus::Succeeded,
        'build_started_at' => '2026-12-22 10:00:05', 'build_finished_at' => '2026-12-22 10:01:45', 'finished_at' => '2026-12-22 10:02:00',
    ]);
    // The node's clock is five seconds behind.
    foreach (['deployment.checkout.started' => '09:59:50', 'deployment.build.started' => '10:00:00', 'deployment.container.started' => $nodeEnd, 'deployment.route.started' => '10:01:55'] as $type => $time) {
        DeploymentEvent::factory()->for($deployment)->create(['type' => $type, 'occurred_at' => "2026-12-22 {$time}"]);
    }

    meterUsage();

    expect(usageCheck($this->node, UsageReconciliationMetric::BuildSeconds))->metered->toBe(100.0)->status->toBe($status);
})->with([
    'the same length' => ['10:01:40', UsageReconciliationStatus::Ok],
    'four seconds apart' => ['10:01:36', UsageReconciliationStatus::Over],
]);

test('a build that a release without the column ended lasts until its deployment did', function (): void {
    [$project] = usageProject($this->node);
    usageCapacityDay($this->node);
    usageCapacityDay($this->node, '2026-12-23');
    Deployment::factory()->for($project)->create([
        'agent_node_id' => $this->node->id, 'sequence' => 2, 'status' => DeploymentStatus::Succeeded,
        'build_started_at' => '2026-12-22 10:00:00', 'finished_at' => '2026-12-22 10:02:00',
    ]);
    $this->travel(1)->days();

    meterUsage();

    expect(usageDayOf($project)->build_seconds)->toBe(120)
        ->and(usageDayOf($project, '2026-12-23')->build_seconds)->toBe(0);
});

test('a build still running counts up to the end of the day', function (): void {
    [$project] = usageProject($this->node);
    usageCapacityDay($this->node);
    Deployment::factory()->for($project)->create([
        'agent_node_id' => $this->node->id, 'sequence' => 2, 'status' => DeploymentStatus::Building,
        'build_started_at' => '2026-12-22 16:59:00', 'finished_at' => null,
    ]);

    meterUsage();

    expect(usageDayOf($project)->build_seconds)->toBe(60);
});

test('only hours in which metering was on are counted', function (): void {
    [$project, $deployment] = usageProject($this->node);
    // On since 22.00 WIB (15.00 UTC), hours 22 and 23 of the day.
    usageCapacityDay($this->node, silentHours: range(0, 21));
    foreach (range(0, 23) as $hour) {
        metricHourRow($deployment, UsageDay::fromDate(USAGE_DAY)->start->addHours($hour), ['active_minutes' => $hour === 3 ? null : 60]);
    }
    usageJob($project, $this->node, '2026-12-22 10:00:00', '2026-12-22 10:05:00');
    usageJob($project, $this->node, '2026-12-22 14:59:00', '2026-12-22 15:01:00');
    Deployment::factory()->for($project)->create([
        'agent_node_id' => $this->node->id, 'sequence' => 2, 'status' => DeploymentStatus::Failed,
        'build_started_at' => '2026-12-22 14:58:00', 'build_finished_at' => '2026-12-22 15:00:30',
    ]);

    meterUsage();

    expect(usageDayOf($project))
        ->web_container_minutes->toBe(120)
        ->job_seconds->toBe(60)
        ->build_seconds->toBe(30)
        ->coverage_ratio->toBe(0.0833);
});

test('a project deleted before the day leaves its node out of the comparison', function (): void {
    [$project] = usageProject($this->node);
    Project::withTrashed()->whereKey($project->id)->update(['deleted_at' => '2026-12-15 10:00:00']);
    usageCapacityDay(idleSleepNode(['token_hash' => 'other']), active: 0);

    meterUsage();

    expect(UsageReconciliation::query()->where('agent_node_id', $this->node->id)->exists())->toBeFalse()
        ->and(ProjectUsageDay::query()->count())->toBe(0);
});

test('erasing the secrets of a deleted project does not lengthen a cancelled job', function (): void {
    [$project] = usageProject($this->node);
    usageCapacityDay($this->node);
    $cancelled = usageJob($project, $this->node, '2026-12-22 10:00:00', null, ['status' => AgentCommandStatus::Cancelled, 'updated_at' => '2026-12-22 10:00:30', 'lease_expires_at' => '2026-12-22 10:15:00']);

    app(PurgeDeletedProjectsAction::class)->eraseSecrets($project);
    expect($cancelled->refresh())->payload->toBeNull()->updated_at->toDateTimeString()->toBe('2026-12-22 10:00:30');
    // Whatever else touches the row, the lease bounds it.
    DB::table('agent_commands')->where('id', $cancelled->id)->update(['updated_at' => '2026-12-22 16:00:00']);

    meterUsage();
    expect(usageDayOf($project)->job_seconds)->toBe(900);
});

test('a build whose events are gone is not judged', function (): void {
    [$project] = usageProject($this->node);
    usageCapacityDay($this->node);
    Deployment::factory()->for($project)->create([
        'agent_node_id' => $this->node->id, 'sequence' => 2, 'status' => DeploymentStatus::Failed,
        'build_started_at' => '2026-12-22 10:00:00', 'build_finished_at' => '2026-12-22 10:01:00',
    ]);

    meterUsage();

    expect(usageCheck($this->node, UsageReconciliationMetric::BuildSeconds))
        ->metered->toBe(60.0)->observed->toBeNull()->status->toBe(UsageReconciliationStatus::Incomplete);
});

test('stored sizes are compared at the last complete snapshot, within 1 % or 1 MB', function (int $reported, UsageReconciliationStatus $status): void {
    usageCapacityDay($this->node, active: 0);
    foreach (range(0, 23) as $hour) {
        AgentNodeStorageSample::query()->create([
            'agent_node_id' => $this->node->id,
            'kind' => UsageStorageKind::Database,
            'hour' => UsageDay::fromDate(USAGE_DAY)->start->addHours($hour),
            'attributed_bytes' => 10 * 1048576,
            'reported_bytes' => $hour === 23 ? null : $reported,
        ]);
    }

    meterUsage();

    expect(usageCheck($this->node, UsageReconciliationMetric::DatabaseBytes)->status)->toBe($status);
})->with([
    'one MB more' => [11 * 1048576, UsageReconciliationStatus::Ok],
    'two MB more' => [12 * 1048576, UsageReconciliationStatus::Over],
]);

test('usage is pruned after the retention, also while metering is off', function (): void {
    [, $deployment] = usageProject($this->node);
    usageCapacityDay($this->node);
    metricHourRow($deployment, '2026-12-22 10:00:00');
    meterUsage();
    config(['sakala.usage_metering.enabled' => false]);

    $this->travelTo(CarbonImmutable::parse('2028-01-22 10:00:00', 'UTC'));
    app(PruneUsageAction::class)->handle();
    expect(ProjectUsageDay::query()->count())->toBe(1);

    $this->travel(1)->days();
    $this->artisan('usage:prune')->assertSuccessful();
    expect(ProjectUsageDay::query()->count())->toBe(0)
        ->and(WorkspaceUsageDay::query()->count())->toBe(0)
        ->and(MeteredDay::query()->count())->toBe(0)
        ->and(UsageReconciliation::query()->count())->toBe(0)
        ->and(AgentNodeCapacityHour::query()->count())->toBe(0);
});

test('the commands do nothing while metering is off', function (): void {
    usageCapacityDay($this->node);
    config(['sakala.usage_metering.enabled' => false]);

    $this->artisan('usage:meter')->assertSuccessful();
    $this->artisan('usage:meter', ['--day' => USAGE_DAY])->assertSuccessful();
    $this->artisan('usage:snapshot-storage')->assertSuccessful();

    expect(MeteredDay::query()->count())->toBe(0)->and(DB::table('usage_storage_snapshots')->count())->toBe(0);
});

test('usage:meter --day meters the running day for a look, and refuses nonsense', function (): void {
    [$project, $deployment] = usageProject($this->node);
    usageCapacityDay($this->node);
    metricHourRow($deployment, '2026-12-22 10:00:00', ['active_minutes' => 12]);
    $this->travelTo(CarbonImmutable::parse('2026-12-22 12:00:00', 'UTC'));

    expect(Artisan::call('usage:meter', ['--day' => USAGE_DAY]))->toBe(0)
        ->and(Artisan::output())->toContain('container_minutes')
        ->and(usageDayOf($project)->web_container_minutes)->toBe(12);
    $this->artisan('usage:meter', ['--day' => '2026-12-23'])->assertFailed();
    $this->artisan('usage:meter', ['--day' => '2026-02-30'])->assertFailed();

    // The night after counts the whole day.
    metricHourRow($deployment, '2026-12-22 14:00:00');
    $this->travelTo(CarbonImmutable::parse(USAGE_NIGHT, 'UTC'));
    meterUsage();
    expect(usageDayOf($project)->web_container_minutes)->toBe(72);
});
