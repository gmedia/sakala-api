<?php

declare(strict_types=1);

use App\Actions\Admin\CreateStopProjectCommandAction;
use App\Actions\Deployment\TransitionDeploymentAction;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\DeploymentStatus;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Enums\ScheduleRunReason;
use App\Enums\ServingMode;
use App\Enums\UptimeStatus;
use App\Exceptions\Runtime\ActiveContainerLimitExceededException;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ScheduleRun;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Learn\ClassSeatSleeper;
use App\Services\Schedule\ScheduleRunLauncher;
use App\Services\Uptime\UptimePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * Static sites served without a container (design
 * audit/DESIGN_SEO_SLEEP_2026-12-11.md, part a), API side. The wire contract
 * is sakala-agent docs/AGENT_API.md "Situs statis tanpa container" at main
 * 6982b9d (PR #167): `static_files: true` only to a node with `static-files`,
 * `serving: files|container` in the result only when asked, and WakeProject,
 * RestartProject, HealthCheck, RefreshRoute, and RunJob fail for such a site,
 * so the API never sends them.
 */

/** What a docker-driver agent advertises once its router reads the static folder. */
const STATIC_FILES_NODE_CAPABILITIES = [...ROLLBACK_CAPABILITIES, AgentNode::STATIC_FILES_CAPABILITY];

function enableStaticFiles(bool $enabled = true): void
{
    config(['sakala.static_files.enabled' => $enabled]);
}

/**
 * A team project live on a node, its deployment served as `$mode`.
 *
 * @return array{team: array{workspace: Workspace, owner: User, member: User, viewer: User, outsider: User, admin: User}, project: Project, deployment: Deployment, node: AgentNode}
 */
function staticFilesSite(ServingMode $mode = ServingMode::Files, RuntimeStatus $runtime = RuntimeStatus::Running, array $capabilities = STATIC_FILES_NODE_CAPABILITIES): array
{
    $node = rollbackNode($capabilities);
    $team = databaseTeam();
    $project = Project::factory()->inWorkspace($team['workspace'], $team['owner'])->create([
        'status' => ProjectStatus::Active,
        'runtime_status' => $runtime,
        'last_deployed_at' => now()->subHour(),
    ]);
    $deployment = Deployment::factory()->for($project)->create([
        'agent_node_id' => $node->id,
        'status' => DeploymentStatus::Succeeded,
        'sequence' => 1,
        'serving_mode' => $mode,
        'started_at' => now()->subMinutes(65),
        'finished_at' => now()->subHour(),
    ]);
    $project->update(['active_deployment_id' => $deployment->id]);

    return ['team' => $team, 'project' => $project->fresh(), 'deployment' => $deployment->fresh(), 'node' => $node];
}

/** A DeployProject for a freshly deployed project on a node with `$capabilities`. */
function staticFilesDeployCommand(array $capabilities): array
{
    $node = rollbackNode($capabilities);
    ['team' => $team, 'project' => $project] = rollbackProject();
    $deployment = rollbackDeploy($project, $team['owner'], ROLLBACK_OLD_COMMIT);
    $command = AgentCommand::query()->where('deployment_id', $deployment->id)->where('type', AgentCommandType::DeployProject)->sole();

    return ['node' => $node, 'project' => $project, 'deployment' => $deployment, 'command' => $command, 'team' => $team];
}

function staticFilesClaimAndComplete(AgentNode $node, AgentCommand $command, ?array $result): void
{
    test()->withHeaders(databaseNodeHeaders($node))->postJson("/api/agent/v1/commands/{$command->id}/claim", [])->assertOk();
    test()->withHeaders(databaseNodeHeaders($node))->postJson("/api/agent/v1/commands/{$command->id}/complete", ['result' => $result])->assertNoContent();
}

function staticFilesCommandsOf(Project $project, AgentCommandType $type)
{
    return AgentCommand::query()->where('project_id', $project->id)->where('type', $type);
}

function staticFilesHeldContainers(Project $project): int
{
    return Project::query()->whereKey($project->id)->holdingContainers()->sole()->heldContainers();
}

// ─── The flag and the payload ────────────────────────────────────────────────

test('flag off: a static-files node receives DeployProject byte for byte as a node without it, and the result keeps container', function (): void {
    enableStaticFiles(false);
    ['node' => $node, 'project' => $project, 'deployment' => $deployment, 'command' => $command] = staticFilesDeployCommand(STATIC_FILES_NODE_CAPABILITIES);

    $asStaticNode = json_encode(polledCommand($node, $command), JSON_THROW_ON_ERROR);
    $node->update(['capabilities' => ROLLBACK_CAPABILITIES]);
    $asPlainNode = json_encode(polledCommand($node, $command), JSON_THROW_ON_ERROR);
    $node->update(['capabilities' => STATIC_FILES_NODE_CAPABILITIES]);

    expect($asStaticNode)->toBe($asPlainNode)
        ->and(polledCommand($node, $command)['payload'])->not->toHaveKey('static_files')
        ->and(array_keys(polledCommand($node, $command)['payload']))->toBe(array_keys($command->payload));

    staticFilesClaimAndComplete($node, $command, ['applied_resources' => ['memory_mb' => 256, 'cpu_millis' => 500, 'pids_limit' => 128]]);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->fresh()->serving_mode)->toBe(ServingMode::Container)
        ->and($project->fresh()->runtime_status)->toBe(RuntimeStatus::Running)
        ->and(staticFilesHeldContainers($project))->toBe(1);
});

test('flag on: static_files: true reaches only a node with the capability, on poll and on claim', function (array $capabilities, bool $expected): void {
    enableStaticFiles();
    ['node' => $node, 'command' => $command] = staticFilesDeployCommand($capabilities);

    $polled = polledCommand($node, $command)['payload'];
    $claimed = $this->withHeaders(databaseNodeHeaders($node))->postJson("/api/agent/v1/commands/{$command->id}/claim", [])->assertOk()->json('data.payload');

    expect(array_key_exists('static_files', $polled))->toBe($expected)
        ->and(array_key_exists('static_files', $claimed))->toBe($expected);

    if ($expected) {
        expect($polled['static_files'])->toBeTrue()->and($claimed['static_files'])->toBeTrue();
    }

    // Nothing is stored: the flag and the node decide when the node asks.
    expect($command->fresh()->payload)->not->toHaveKey('static_files');
})->with([
    'static-files node' => [STATIC_FILES_NODE_CAPABILITIES, true],
    'node without it' => [ROLLBACK_CAPABILITIES, false],
]);

test('only DeployProject carries static_files', function (): void {
    enableStaticFiles();
    ['project' => $project, 'deployment' => $deployment, 'node' => $node] = staticFilesSite(ServingMode::Container);
    $stop = AgentCommand::factory()->create([
        'type' => AgentCommandType::StopProject, 'status' => AgentCommandStatus::Pending,
        'project_id' => $project->id, 'deployment_id' => $deployment->id, 'agent_node_id' => $node->id, 'payload' => [], 'expires_at' => null,
    ]);

    expect(polledCommand($node, $stop)['payload'])->toBe([]);
});

test('serving: files marks the deployment, the project shows it, and it holds no container slot', function (): void {
    enableStaticFiles();
    ['node' => $node, 'project' => $project, 'deployment' => $deployment, 'command' => $command, 'team' => $team] = staticFilesDeployCommand(STATIC_FILES_NODE_CAPABILITIES);

    staticFilesClaimAndComplete($node, $command, ['applied_resources' => null, 'serving' => 'files']);

    expect($deployment->fresh()->serving_mode)->toBe(ServingMode::Files)
        ->and($project->fresh()->runtime_status)->toBe(RuntimeStatus::Running)
        ->and(staticFilesHeldContainers($project))->toBe(0);

    $this->actingAs($team['viewer'], 'web')->getJson("/api/v1/app/projects/{$project->id}")
        ->assertOk()
        ->assertJsonPath('data.serving_mode', 'files');
});

test('serving: container keeps the deployment a container', function (): void {
    enableStaticFiles();
    ['node' => $node, 'project' => $project, 'deployment' => $deployment, 'command' => $command, 'team' => $team] = staticFilesDeployCommand(STATIC_FILES_NODE_CAPABILITIES);

    staticFilesClaimAndComplete($node, $command, ['serving' => 'container']);

    expect($deployment->fresh()->serving_mode)->toBe(ServingMode::Container)
        ->and(staticFilesHeldContainers($project))->toBe(1);

    $this->actingAs($team['viewer'], 'web')->getJson("/api/v1/app/projects/{$project->id}")
        ->assertJsonPath('data.serving_mode', 'container');
});

test('serving_mode is null without an active deployment', function (): void {
    $team = databaseTeam();
    $project = Project::factory()->inWorkspace($team['workspace'], $team['owner'])->create();

    $this->actingAs($team['owner'], 'web')->getJson("/api/v1/app/projects/{$project->id}")
        ->assertOk()
        ->assertJsonPath('data.serving_mode', null);
});

test('a deployment in progress still counts its containers, so admission stays conservative', function (): void {
    ['project' => $project] = staticFilesSite();
    Deployment::factory()->for($project)->create(['status' => DeploymentStatus::Queued, 'sequence' => 2, 'replicas' => 1]);

    expect(staticFilesHeldContainers($project))->toBe(1);
});

test('redeploying a site served as files needs free slots for its containers, because it may come back as one', function (): void {
    $node = rollbackNode(STATIC_FILES_NODE_CAPABILITIES);
    ['team' => $team, 'project' => $site] = rollbackProject(profile: ['max_active_containers' => 1]);
    $live = Deployment::factory()->for($site)->create([
        'agent_node_id' => $node->id, 'status' => DeploymentStatus::Succeeded, 'sequence' => 1,
        'serving_mode' => ServingMode::Files, 'commit_sha' => ROLLBACK_OLD_COMMIT, 'finished_at' => now()->subHour(),
    ]);
    $site->update(['active_deployment_id' => $live->id, 'runtime_status' => RuntimeStatus::Running, 'status' => ProjectStatus::Active]);
    $other = Project::factory()->inWorkspace($team['workspace'], $team['owner'])->create(['status' => ProjectStatus::Active, 'runtime_status' => RuntimeStatus::Running]);
    $running = Deployment::factory()->for($other)->create(['agent_node_id' => $node->id, 'status' => DeploymentStatus::Succeeded, 'sequence' => 1]);
    $other->update(['active_deployment_id' => $running->id]);

    expect(staticFilesHeldContainers($site->fresh()))->toBe(0)
        ->and(staticFilesHeldContainers($other->fresh()))->toBe(1)
        ->and(fn () => rollbackDeploy($site, $team['owner'], ROLLBACK_NEW_COMMIT))->toThrow(ActiveContainerLimitExceededException::class);
});

// ─── Sleep: the idle sweep, class seats ──────────────────────────────────────

test('the idle sweep never asks to sleep a site served as files', function (ServingMode $mode, int $expected): void {
    config(['sakala.project.idle_sleep_minutes' => 30]);
    $node = idleSleepNode(['capabilities' => [...STATIC_FILES_NODE_CAPABILITIES, 'idle-sleep']]);
    idleSleepProject($node, ['last_request_at' => now()->subMinutes(31)], ['serving_mode' => $mode]);

    $this->artisan('projects:sleep-idle')
        ->expectsOutputToContain("Asked {$expected} idle project(s) to sleep.")
        ->assertSuccessful();

    expect(AgentCommand::query()->where('type', AgentCommandType::SleepProject)->count())->toBe($expected);
})->with([
    'files' => [ServingMode::Files, 0],
    'container' => [ServingMode::Container, 1],
]);

test('a class ending never sleeps a seat project served as files', function (ServingMode $mode, int $expected): void {
    ['project' => $project] = staticFilesSite($mode);

    $created = app(ClassSeatSleeper::class)->sleep([$project->workspace_id], ClassSeatSleeper::REASON_CLASSROOM_ENDED, (string) $project->workspace_id);

    expect($created)->toBe($expected)
        ->and(staticFilesCommandsOf($project, AgentCommandType::SleepProject)->count())->toBe($expected);
})->with([
    'files' => [ServingMode::Files, 0],
    'container' => [ServingMode::Container, 1],
]);

// ─── Wake: Console and the sleeping page ─────────────────────────────────────

test('the Console wake answers 409 STATIC_FILES_NEVER_SLEEP and queues nothing', function (RuntimeStatus $runtime): void {
    ['team' => $team, 'project' => $project] = staticFilesSite(runtime: $runtime);

    $this->actingAs($team['member'], 'web')->postJson("/api/v1/app/projects/{$project->id}/wake")
        ->assertConflict()
        ->assertJsonPath('code', 'STATIC_FILES_NEVER_SLEEP');

    expect(staticFilesCommandsOf($project, AgentCommandType::WakeProject)->count())->toBe(0);
})->with([
    'running' => [RuntimeStatus::Running],
    // A state that should not happen still never sends a WakeProject.
    'sleeping' => [RuntimeStatus::Sleeping],
]);

test('the public wake, which Edge uses while holding a navigation, answers 202 with an empty body and queues nothing', function (RuntimeStatus $runtime): void {
    ['project' => $project] = staticFilesSite(runtime: $runtime);

    $this->postJson("/api/v1/public/projects/{$project->slug}/wake")
        ->assertStatus(202)
        ->assertNoContent(202);

    expect(staticFilesCommandsOf($project, AgentCommandType::WakeProject)->count())->toBe(0);
})->with([
    'running' => [RuntimeStatus::Running],
    'sleeping' => [RuntimeStatus::Sleeping],
]);

test('a sleeping container project still wakes', function (): void {
    ['team' => $team, 'project' => $project] = staticFilesSite(ServingMode::Container, RuntimeStatus::Sleeping);

    $this->actingAs($team['member'], 'web')->postJson("/api/v1/app/projects/{$project->id}/wake")->assertStatus(202);

    expect(staticFilesCommandsOf($project, AgentCommandType::WakeProject)->count())->toBe(1);
});

// ─── Restart and reconcile ───────────────────────────────────────────────────

test('a restart answers 409 STATIC_FILES_NO_CONTAINER and queues nothing', function (): void {
    ['team' => $team, 'project' => $project] = staticFilesSite();

    $this->actingAs($team['member'], 'web')->postJson("/api/v1/app/projects/{$project->id}/restart")
        ->assertConflict()
        ->assertJsonPath('code', 'STATIC_FILES_NO_CONTAINER');

    expect(staticFilesCommandsOf($project, AgentCommandType::RestartProject)->count())->toBe(0);
});

test('an admin reconciliation answers 409 STATIC_FILES_NO_CONTAINER and queues nothing', function (): void {
    ['project' => $project] = staticFilesSite();

    $this->actingAs(adminApiAdmin(), 'web')->postJson("/api/v1/admin/projects/{$project->id}/reconcile", [
        'reason' => 'route missing after host restart',
        'desired_state' => 'running',
        'actions' => ['restore_route'],
    ])->assertConflict()->assertJsonPath('code', 'STATIC_FILES_NO_CONTAINER');

    expect(staticFilesCommandsOf($project, AgentCommandType::ReconcileWorkload)->count())->toBe(0);
});

// ─── Suspension ──────────────────────────────────────────────────────────────

test('suspending a site served as files stops it instead of sleeping it, and lifting it leaves nothing to wake', function (): void {
    ['project' => $project, 'deployment' => $deployment, 'node' => $node] = staticFilesSite();
    $admin = adminApiAdmin();

    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/projects/{$project->id}/suspend", ['reason' => 'Laporan phishing'])
        ->assertAccepted()
        ->assertJsonPath('data.command.type', 'StopProject');

    $stop = staticFilesCommandsOf($project, AgentCommandType::StopProject)->sole();

    expect(staticFilesCommandsOf($project, AgentCommandType::SleepProject)->count())->toBe(0)
        ->and($stop->deployment_id)->toBe($deployment->id)
        ->and($stop->payload)->toBe([])
        ->and($stop->request_context)->toMatchArray(['reason' => 'Laporan phishing', 'source' => AgentCommand::SUSPENSION_STOP_SOURCE])
        ->and($stop->isSuspensionStop())->toBeTrue()
        ->and($stop->carriesOutSuspension())->toBeTrue();

    // While the stop is open, lifting the suspension waits.
    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/projects/{$project->id}/unsuspend", ['reason' => 'Banding diterima'])
        ->assertConflict();

    staticFilesClaimAndComplete($node, $stop, ['status' => 'already_stopped']);

    $project->refresh();
    expect($project->runtime_status)->toBe(RuntimeStatus::Stopped)
        ->and($project->active_deployment_id)->toBeNull()
        ->and(AuditEvent::query()->where('action', 'project.suspend_completed')->where('subject_id', $project->id)->exists())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'project.stop_completed')->exists())->toBeFalse();

    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/projects/{$project->id}/unsuspend", ['reason' => 'Banding diterima'])
        ->assertAccepted()
        ->assertJsonPath('data.wake', 'nothing_to_wake');

    expect(staticFilesCommandsOf($project, AgentCommandType::WakeProject)->count())->toBe(0)
        ->and($project->fresh()->status)->toBe(ProjectStatus::Active);
});

test('a failed suspension stop is audited as a failed suspension', function (): void {
    ['project' => $project, 'node' => $node] = staticFilesSite();

    $this->actingAs(adminApiAdmin(), 'web')->postJson("/api/v1/admin/projects/{$project->id}/suspend", ['reason' => 'Laporan phishing'])->assertAccepted();
    $stop = staticFilesCommandsOf($project, AgentCommandType::StopProject)->sole();

    $this->withHeaders(databaseNodeHeaders($node))->postJson("/api/agent/v1/commands/{$stop->id}/claim", [])->assertOk();
    $this->withHeaders(databaseNodeHeaders($node))->postJson("/api/agent/v1/commands/{$stop->id}/fail", [
        'error_code' => 'runtime_route_failed',
        'error_message' => 'caddy reload failed',
    ])->assertNoContent();

    expect(AuditEvent::query()->where('action', 'project.suspend_failed')->where('subject_id', $project->id)->exists())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'project.stop_failed')->exists())->toBeFalse();
});

test('an admin stop of a site served as files stays a plain stop', function (): void {
    ['project' => $project, 'deployment' => $deployment] = staticFilesSite();

    $stop = app(CreateStopProjectCommandAction::class)->handle(deployment: $deployment, reason: 'operator');

    expect($stop->request_context)->not->toHaveKey('source')
        ->and($stop->isSuspensionStop())->toBeFalse()
        ->and($stop->carriesOutSuspension())->toBeFalse();
});

test('a deployment that finishes as files after a suspension is stopped, not put to sleep', function (ServingMode $mode, AgentCommandType $expected): void {
    ['project' => $project, 'node' => $node] = staticFilesSite(ServingMode::Container);
    $project->update(['status' => ProjectStatus::Suspended]);
    $deployment = Deployment::factory()->for($project)->create([
        'agent_node_id' => $node->id,
        'status' => DeploymentStatus::Queued,
        'sequence' => 2,
        'serving_mode' => $mode,
    ]);

    app(TransitionDeploymentAction::class)->handle($deployment, DeploymentStatus::Succeeded);

    $command = AgentCommand::query()->where('deployment_id', $deployment->id)->sole();

    expect($command->type)->toBe($expected)
        ->and($command->request_context['reason'])->toBe('deployment_completed_after_suspend');
})->with([
    'files' => [ServingMode::Files, AgentCommandType::StopProject],
    'container' => [ServingMode::Container, AgentCommandType::SleepProject],
]);

// ─── Scheduled jobs ──────────────────────────────────────────────────────────

test('a schedule of a site served as files never sends a RunJob: run now answers 409 with static_files', function (): void {
    enableWorkersAndSchedules();
    ['team' => $team, 'project' => $project] = workerProject([...WORKER_SCHEDULE_CAPABILITIES, AgentNode::STATIC_FILES_CAPABILITY]);
    $live = deployLive($project, $team['owner']);
    $live->update(['serving_mode' => ServingMode::Files]);
    $schedule = scheduleFor($project);

    expect(app(ScheduleRunLauncher::class)->blockingReason($schedule))->toBe(ScheduleRunReason::StaticFiles);

    $this->actingAs($team['member'])->postJson("/api/v1/app/projects/{$project->id}/schedules/{$schedule->id}/runs")
        ->assertConflict()
        ->assertJsonPath('code', 'SCHEDULE_RUN_REFUSED')
        ->assertJsonPath('reason', 'static_files');

    expect(ScheduleRun::query()->count())->toBe(0)
        ->and(AgentCommand::query()->where('type', AgentCommandType::RunJob)->count())->toBe(0);
});

// ─── Uptime ──────────────────────────────────────────────────────────────────

test('uptime reads not_monitored with reason static_files', function (): void {
    config(['sakala.uptime.enabled' => true]);
    $node = idleSleepNode(['capabilities' => ['docker-runtime', UptimePolicy::CAPABILITY, AgentNode::STATIC_FILES_CAPABILITY]]);
    [$project] = idleSleepProject($node, deploymentOverrides: ['serving_mode' => ServingMode::Files]);

    $this->actingAs($project->user)->getJson("/api/v1/app/projects/{$project->id}/uptime")
        ->assertOk()
        ->assertJsonPath('data.status', UptimeStatus::NotMonitored->value)
        ->assertJsonPath('data.not_monitored_reason', 'static_files');
});
