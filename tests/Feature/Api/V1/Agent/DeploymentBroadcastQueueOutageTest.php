<?php

declare(strict_types=1);

use App\Actions\Deployment\TransitionDeploymentAction;
use App\Enums\AgentAuthStatus;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\DeploymentEventLevel;
use App\Enums\DeploymentStatus;
use App\Enums\LogStream;
use App\Enums\RuntimeStatus;
use App\Events\Deployment\DeploymentEventCreated;
use App\Events\Deployment\DeploymentLogCreated;
use App\Events\Deployment\DeploymentUpdated;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\Deployment;
use App\Models\DeploymentEvent;
use App\Models\DeploymentLog;
use App\Models\Project;
use App\Notifications\UserAlertNotification;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;

// The deployment broadcasts (`deployment.updated`, `deployment.event.created`,
// `deployment.log.created`) are queued after the write commits, and a queue
// that cannot take them is reported without failing the deployment, the
// agent's report, or the commit's other callbacks.

uses(RefreshDatabase::class);

const OUTAGE_AGENT_TOKEN = 'broadcast-outage-token';

beforeEach(function (): void {
    Notification::fake();

    $this->agent = AgentNode::factory()->create([
        'auth_status' => AgentAuthStatus::Active,
        'token_hash' => hash_hmac('sha256', OUTAGE_AGENT_TOKEN, (string) config('app.key')),
    ]);
    $this->project = Project::factory()->create();
    $this->deployment = Deployment::factory()->for($this->project)->create([
        'sequence' => 1,
        'status' => DeploymentStatus::HealthChecking,
        'requested_by' => $this->project->user_id,
    ]);
    $this->command = AgentCommand::factory()->create([
        'project_id' => $this->project->id,
        'deployment_id' => $this->deployment->id,
        'agent_node_id' => $this->agent->id,
        'type' => AgentCommandType::DeployProject,
        'status' => AgentCommandStatus::Running,
        'payload' => [
            'log_bounds' => ['max_line_length' => 4096, 'max_batch_lines' => 500, 'max_total_bytes' => 10 * 1024 * 1024],
        ],
    ]);
    $this->headers = ['Authorization' => 'Bearer '.OUTAGE_AGENT_TOKEN, 'X-Agent-Id' => $this->agent->agent_id];
});

/**
 * Sends every queued job to a `database` queue whose table does not exist, on
 * a second connection to the same database. The second connection keeps the
 * failing insert out of the test's own transaction: on PostgreSQL a failed
 * statement there would abort it (25P02), which production never sees, since
 * the broadcast is queued only after the outermost transaction commits.
 */
function breakTheQueue(): void
{
    config([
        'database.connections.broken_queue' => config('database.connections.'.config('database.default')),
        'queue.default' => 'database',
        'queue.connections.database.connection' => 'broken_queue',
        'queue.connections.database.table' => 'jobs_missing',
    ]);
}

/** Sends every queued job to the real `database` queue (the `jobs` table). */
function useTheDatabaseQueue(): void
{
    config(['queue.default' => 'database']);
}

/** @return list<object> the broadcast events in the `jobs` table, in queue order */
function queuedBroadcasts(): array
{
    return DB::table('jobs')->orderBy('id')->pluck('payload')
        ->map(static function (string $payload): object {
            $job = unserialize(json_decode($payload, true)['data']['command']);
            assert($job instanceof BroadcastEvent);

            return $job->event;
        })
        ->values()
        ->all();
}

test('the agent completion is accepted and the deployment goes live while the queue is down', function (): void {
    $exceptions = Exceptions::fake();
    breakTheQueue();

    $this->withHeaders($this->headers)
        ->postJson("/api/agent/v1/commands/{$this->command->id}/complete", ['result' => null])
        ->assertNoContent();

    expect($this->deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($this->command->fresh()->status)->toBe(AgentCommandStatus::Succeeded)
        ->and($this->project->fresh()->active_deployment_id)->toBe($this->deployment->id)
        ->and($this->project->fresh()->runtime_status)->toBe(RuntimeStatus::Running)
        ->and(DeploymentEvent::query()->where('type', 'deployment.succeeded')->count())->toBe(1);

    // Registered after the broadcasts in the same commit: a failed broadcast no longer skips it.
    Notification::assertSentTo($this->project->user, UserAlertNotification::class);
    $exceptions->assertReported(QueryException::class);

    // A retry from the agent stays idempotent.
    $this->withHeaders($this->headers)
        ->postJson("/api/agent/v1/commands/{$this->command->id}/complete", ['result' => null])
        ->assertNoContent();
});

test('the agent failure is recorded while the queue is down', function (): void {
    $exceptions = Exceptions::fake();
    breakTheQueue();

    $this->withHeaders($this->headers)
        ->postJson("/api/agent/v1/commands/{$this->command->id}/fail", [
            'error_code' => 'runtime_health_check_failed',
            'error_message' => 'The health check never answered.',
        ])
        ->assertNoContent();

    $deployment = $this->deployment->fresh();
    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_code)->toBe('runtime_health_check_failed')
        ->and($this->command->fresh()->status)->toBe(AgentCommandStatus::Failed)
        ->and($this->project->fresh()->runtime_status)->toBe(RuntimeStatus::Failed);

    Notification::assertSentTo($this->project->user, UserAlertNotification::class);
    $exceptions->assertReported(QueryException::class);
});

test('agent event and log reports are acknowledged while the queue is down', function (): void {
    $exceptions = Exceptions::fake();
    breakTheQueue();

    $this->withHeaders($this->headers)
        ->postJson("/api/agent/v1/commands/{$this->command->id}/events", [
            'level' => DeploymentEventLevel::Info->value,
            'type' => 'deployment.route.started',
            'message' => 'Configuring the route.',
            'metadata' => [],
            'occurred_at' => now()->toIso8601String(),
        ])
        ->assertOk()
        ->assertJsonPath('data.accepted_count', 1);

    $this->withHeaders($this->headers)
        ->postJson("/api/agent/v1/commands/{$this->command->id}/logs", ['logs' => [[
            'stream' => LogStream::Stdout->value,
            'message' => 'Listening on port 8080',
            'recorded_at' => now()->toIso8601String(),
        ]]])
        ->assertOk()
        ->assertJsonPath('data.accepted_count', 1);

    expect($this->deployment->fresh()->status)->toBe(DeploymentStatus::Routing)
        ->and(DeploymentEvent::query()->where('type', 'deployment.route.started')->count())->toBe(1)
        ->and(DeploymentLog::query()->where('message', 'Listening on port 8080')->count())->toBe(1);
    $exceptions->assertReported(QueryException::class);
});

test('a transition with its own timeline completes while the queue is down', function (): void {
    $exceptions = Exceptions::fake();
    breakTheQueue();

    $result = app(TransitionDeploymentAction::class)->handle($this->deployment, DeploymentStatus::Succeeded);

    expect($result->status)->toBe(DeploymentStatus::Succeeded)
        ->and($this->deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($this->project->fresh()->active_deployment_id)->toBe($this->deployment->id);
    $exceptions->assertReported(QueryException::class);
});

test('a working queue gets each broadcast once, in the order it had before', function (): void {
    useTheDatabaseQueue();

    $this->withHeaders($this->headers)
        ->postJson("/api/agent/v1/commands/{$this->command->id}/complete", ['result' => null])
        ->assertNoContent();

    $broadcasts = queuedBroadcasts();

    // The order the queue had before: the nested timeline writes commit (and
    // queue) first. The Console guards each stream by its own `sequence`.
    expect(array_map(static fn (object $event): string => $event::class, $broadcasts))->toBe([
        DeploymentEventCreated::class,
        DeploymentLogCreated::class,
        DeploymentUpdated::class,
    ]);

    $payloads = array_map(static fn (object $event): array => $event->broadcastWith(), $broadcasts);
    expect($payloads[0]['type'])->toBe('deployment.succeeded')
        ->and($payloads[1]['message'])->toBe('Deployment succeeded.')
        ->and($payloads[2]['status'])->toBe(DeploymentStatus::Succeeded->value)
        ->and(array_column($payloads, 'sequence'))->toBe([2, 3, 1]);

    // A retry changes nothing and announces nothing again.
    $this->withHeaders($this->headers)
        ->postJson("/api/agent/v1/commands/{$this->command->id}/complete", ['result' => null])
        ->assertNoContent();

    expect(queuedBroadcasts())->toHaveCount(3);
});

test('nothing is queued before the write commits, and nothing after a rollback', function (): void {
    useTheDatabaseQueue();

    try {
        DB::transaction(function (): void {
            app(TransitionDeploymentAction::class)->handle($this->deployment, DeploymentStatus::Succeeded);

            expect(queuedBroadcasts())->toBe([]);

            throw new RuntimeException('Rolled back.');
        });
    } catch (RuntimeException) {
        // Expected.
    }

    expect($this->deployment->fresh()->status)->toBe(DeploymentStatus::HealthChecking)
        ->and(queuedBroadcasts())->toBe([]);
});
