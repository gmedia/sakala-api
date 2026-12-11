<?php

declare(strict_types=1);

use App\Enums\AgentAuthStatus;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\AgentNodeDesiredState;
use App\Enums\AgentNodeStatus;
use App\Enums\DeploymentStatus;
use App\Enums\LogStream;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\Deployment;
use App\Models\DeploymentLog;
use App\Models\Project;
use App\Models\ProjectRuntimeLogDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/**
 * Runtime lines at ingest: how they are recognised (`[runtime] ` prefix on a
 * DeployProject, not a job), and the project's daily budget while runtime log
 * search is on. With the flag off, budgets stay exactly as before.
 */
const RUNTIME_LOG_TOKEN = 'runtime-log-token';

function runtimeLogNode(): AgentNode
{
    return AgentNode::factory()->create([
        'auth_status' => AgentAuthStatus::Active,
        'status' => AgentNodeStatus::Ready,
        'protocol_version' => 4,
        'desired_state' => AgentNodeDesiredState::Active,
        'capabilities' => ['docker-runtime', 'dockerfile-build', 'runtime-log-window'],
        'last_seen_at' => now(),
        'token_hash' => hash_hmac('sha256', RUNTIME_LOG_TOKEN, (string) config('app.key')),
    ]);
}

/** @return array{node: AgentNode, project: Project, deployment: Deployment, command: AgentCommand} */
function runtimeLogContext(
    AgentCommandType $type = AgentCommandType::DeployProject,
    AgentCommandStatus $status = AgentCommandStatus::Succeeded,
    array $payload = [],
): array {
    $node = runtimeLogNode();
    $project = Project::factory()->create();
    $deployment = Deployment::factory()->for($project)->create([
        'sequence' => 1,
        'status' => DeploymentStatus::Succeeded,
        'agent_node_id' => $node->id,
    ]);
    $command = AgentCommand::factory()->create([
        'type' => $type,
        'status' => $status,
        'project_id' => $project->id,
        'deployment_id' => $deployment->id,
        'agent_node_id' => $node->id,
        'payload' => $payload,
    ]);

    return compact('node', 'project', 'deployment', 'command');
}

/** @param list<array<string, mixed>> $lines */
function postRuntimeLines(AgentNode $node, AgentCommand $command, array $lines, ?string $key = null): TestResponse
{
    return test()->withHeaders([
        'Authorization' => 'Bearer '.RUNTIME_LOG_TOKEN,
        'X-Agent-Id' => $node->agent_id,
        'Idempotency-Key' => $key ?? (string) Str::uuid(),
    ])->postJson("/api/agent/v1/commands/{$command->id}/logs", ['logs' => $lines]);
}

/** @return array{stream: string, message: string, recorded_at: string} */
function runtimeLine(string $text, ?string $process = null, string $stream = 'stdout'): array
{
    return [
        'stream' => $stream,
        'message' => '[runtime] '.$text,
        'recorded_at' => now()->toIso8601String(),
        ...($process === null ? [] : ['process' => $process]),
    ];
}

function runtimeCapNotice(): string
{
    return '[sakala] Log runtime proyek ini mencapai batas 4 MB hari ini. Baris berikutnya tidak disimpan sampai 07.00 WIB.';
}

// ─── Classification (flag off and on) ───────────────────────────────────────

test('the follower batch is stored with its project and marked runtime, build lines are not', function (): void {
    ['node' => $node, 'project' => $project, 'command' => $command, 'deployment' => $deployment] = runtimeLogContext();
    $fixture = agentReportFixture('runtime-logs-batch');

    postRuntimeLines($node, $command, $fixture['logs'])->assertOk()
        ->assertJsonPath('data.accepted_count', count($fixture['logs']));
    postRuntimeLines($node, $command, [[
        'stream' => 'system', 'message' => '[docker-build] exporting to image', 'recorded_at' => now()->toIso8601String(),
    ]])->assertOk();

    $stored = DeploymentLog::query()->where('deployment_id', $deployment->id)->orderBy('sequence')->get();

    expect($stored)->toHaveCount(5)
        ->and($stored->pluck('project_id')->unique()->all())->toBe([$project->id])
        ->and($stored->pluck('runtime')->all())->toBe([true, true, true, true, false])
        ->and($stored[3]->process)->toBe('queue');
});

test('a prefixed line is not runtime on a job, on a RunJob, or without the exact prefix', function (): void {
    ['node' => $node, 'command' => $deploy, 'deployment' => $deployment] = runtimeLogContext();

    postRuntimeLines($node, $deploy, [
        runtimeLine('migrating', process: 'job'),
        ['stream' => 'stdout', 'message' => '[runtime]no space', 'recorded_at' => now()->toIso8601String()],
        ['stream' => 'stdout', 'message' => 'GET / 200', 'recorded_at' => now()->toIso8601String()],
    ])->assertOk();

    $runJob = AgentCommand::factory()->create([
        'type' => AgentCommandType::RunJob,
        'status' => AgentCommandStatus::Running,
        'project_id' => $deployment->project_id,
        'deployment_id' => $deployment->id,
        'agent_node_id' => $node->id,
        'payload' => [],
    ]);
    postRuntimeLines($node, $runJob, [runtimeLine('job output')])->assertOk();

    expect(DeploymentLog::query()->where('deployment_id', $deployment->id)->where('runtime', true)->count())->toBe(0)
        ->and(DeploymentLog::query()->where('deployment_id', $deployment->id)->whereNull('project_id')->count())->toBe(0);
});

// ─── Flag off: budgets byte-for-byte as before ───────────────────────────────

test('with search off runtime lines spend the command budget and a full budget still answers 422', function (): void {
    ['node' => $node, 'command' => $command] = runtimeLogContext(payload: ['log_bounds' => ['max_total_bytes' => 40]]);
    $line = runtimeLine('0123456789abcdef'); // 26 bytes with the prefix

    postRuntimeLines($node, $command, [$line])->assertOk();
    expect($command->fresh()->reported_log_bytes)->toBe(26);

    postRuntimeLines($node, $command, [$line])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['logs']);

    expect(ProjectRuntimeLogDay::query()->count())->toBe(0)
        ->and($command->fresh()->reported_log_bytes)->toBe(26);
});

test('with search off a worker runtime line keeps its per-process command budget', function (): void {
    ['node' => $node, 'command' => $command] = runtimeLogContext(payload: ['log_bounds' => ['max_total_bytes' => 30]]);

    postRuntimeLines($node, $command, [runtimeLine('0123456789abcdef', process: 'queue')])->assertOk();

    expect($command->fresh()->process_log_bytes)->toBe(['queue' => 26]);

    postRuntimeLines($node, $command, [runtimeLine('0123456789abcdef', process: 'queue')])
        ->assertUnprocessable();
});

// ─── Flag on: the daily budget ───────────────────────────────────────────────

test('with search on runtime lines spend the daily budget, not the command budget', function (): void {
    config(['sakala.runtime_log_search.enabled' => true]);
    ['node' => $node, 'project' => $project, 'command' => $command] = runtimeLogContext(payload: ['log_bounds' => ['max_total_bytes' => 10]]);

    $body = postRuntimeLines($node, $command, [runtimeLine('first line'), runtimeLine('second', process: 'queue')])
        ->assertOk()
        ->json('data');

    expect($body)->toBe(['accepted_count' => 2, 'duplicate_count' => 0, 'first_sequence' => 1, 'last_sequence' => 2])
        ->and($command->fresh()->reported_log_bytes)->toBe(0)
        ->and($command->fresh()->process_log_bytes)->toBeNull();

    $usage = ProjectRuntimeLogDay::query()->where('project_id', $project->id)->sole();
    expect($usage->day)->toBe(now()->utc()->format('Y-m-d'))
        ->and($usage->bytes)->toBe(strlen('[runtime] first line') + strlen('[runtime] second'))
        ->and($usage->lines)->toBe(2)
        ->and($usage->dropped_lines)->toBe(0)
        ->and($usage->cap_noticed_at)->toBeNull();
});

test('lines over the daily budget are acknowledged and dropped, and the notice is stored once', function (): void {
    config(['sakala.runtime_log_search.enabled' => true, 'sakala.runtime_log_search.daily_bytes' => 50]);
    ['node' => $node, 'project' => $project, 'command' => $command, 'deployment' => $deployment] = runtimeLogContext();
    $line = runtimeLine('0123456789abcdef'); // 26 bytes

    // 26 fits, 52 does not: the second and third are dropped, the notice takes their place.
    $first = postRuntimeLines($node, $command, [$line, $line, $line])->assertOk()->json('data');

    expect($first)->toBe(['accepted_count' => 3, 'duplicate_count' => 0, 'first_sequence' => 1, 'last_sequence' => 1]);

    $stored = DeploymentLog::query()->where('deployment_id', $deployment->id)->orderBy('sequence')->get();
    expect($stored)->toHaveCount(2)
        ->and($stored[1]->message)->toBe('[sakala] Log runtime proyek ini mencapai batas 50 B hari ini. Baris berikutnya tidak disimpan sampai 07.00 WIB.')
        ->and($stored[1]->stream)->toBe(LogStream::System)
        ->and($stored[1]->runtime)->toBeTrue()
        ->and($stored[1]->project_id)->toBe($project->id)
        ->and($stored[1]->sequence)->toBe(2);

    // Everything later that day is dropped without another notice, still 200, never 422.
    $second = postRuntimeLines($node, $command, [runtimeLine('x')])->assertOk()->json('data');

    expect($second)->toBe(['accepted_count' => 1, 'duplicate_count' => 0, 'first_sequence' => 2, 'last_sequence' => 2])
        ->and(DeploymentLog::query()->where('deployment_id', $deployment->id)->count())->toBe(2);

    $usage = ProjectRuntimeLogDay::query()->where('project_id', $project->id)->sole();
    expect($usage->bytes)->toBe(26)
        ->and($usage->lines)->toBe(1)
        ->and($usage->dropped_lines)->toBe(3)
        ->and($usage->dropped_bytes)->toBe(26 + 26 + strlen('[runtime] x'))
        ->and($usage->cap_noticed_at)->not->toBeNull();
});

test('the notice names the default budget as 4 MB', function (): void {
    config(['sakala.runtime_log_search.enabled' => true]);
    ['node' => $node, 'project' => $project, 'command' => $command, 'deployment' => $deployment] = runtimeLogContext();
    ProjectRuntimeLogDay::query()->create([
        'project_id' => $project->id, 'day' => now()->utc()->format('Y-m-d'), 'bytes' => 4 * 1024 * 1024,
    ]);

    postRuntimeLines($node, $command, [runtimeLine('over')])->assertOk()->assertJsonPath('data.accepted_count', 1);

    expect(DeploymentLog::query()->where('deployment_id', $deployment->id)->sole()->message)->toBe(runtimeCapNotice());
});

test('the budget starts again on the next UTC day, at 07.00 WIB', function (): void {
    config(['sakala.runtime_log_search.enabled' => true, 'sakala.runtime_log_search.daily_bytes' => 30]);
    $this->travelTo(now()->utc()->setTime(23, 59, 0));
    ['node' => $node, 'project' => $project, 'command' => $command] = runtimeLogContext();

    postRuntimeLines($node, $command, [runtimeLine('0123456789abcdef'), runtimeLine('0123456789abcdef')])->assertOk();

    $this->travel(2)->minutes();
    postRuntimeLines($node, $command, [runtimeLine('0123456789abcdef')])->assertOk();

    $days = ProjectRuntimeLogDay::query()->where('project_id', $project->id)->orderBy('day')->get();
    expect($days)->toHaveCount(2)
        ->and($days[0]->dropped_lines)->toBe(1)
        ->and($days[1]->lines)->toBe(1)
        ->and($days[1]->dropped_lines)->toBe(0);
});

test('build lines keep the per-command 422 while runtime lines are on the daily budget', function (): void {
    config(['sakala.runtime_log_search.enabled' => true]);
    ['node' => $node, 'command' => $command] = runtimeLogContext(
        status: AgentCommandStatus::Running,
        payload: ['log_bounds' => ['max_total_bytes' => 20]],
    );
    $build = ['stream' => 'system', 'message' => '[docker-build] step 1/9 done', 'recorded_at' => now()->toIso8601String()];

    postRuntimeLines($node, $command, [$build])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['logs']);

    // A runtime line far over the command budget is fine.
    postRuntimeLines($node, $command, [runtimeLine(str_repeat('a', 100))])->assertOk();
});

test('a replayed runtime batch is acknowledged as duplicates without spending the budget again', function (): void {
    config(['sakala.runtime_log_search.enabled' => true]);
    ['node' => $node, 'project' => $project, 'command' => $command] = runtimeLogContext();
    $key = (string) Str::uuid();
    $lines = [runtimeLine('one'), runtimeLine('two')];

    postRuntimeLines($node, $command, $lines, $key)->assertOk();
    postRuntimeLines($node, $command, $lines, $key)
        ->assertOk()
        ->assertExactJson(['data' => ['accepted_count' => 2, 'duplicate_count' => 2, 'first_sequence' => 1, 'last_sequence' => 2]]);

    expect(ProjectRuntimeLogDay::query()->where('project_id', $project->id)->sole()->lines)->toBe(2);
});

test('runtime lines on a failed deploy command are still refused with 409', function (): void {
    config(['sakala.runtime_log_search.enabled' => true]);
    ['node' => $node, 'command' => $command] = runtimeLogContext(status: AgentCommandStatus::Failed);

    postRuntimeLines($node, $command, [runtimeLine('late')])->assertConflict();

    expect(ProjectRuntimeLogDay::query()->count())->toBe(0);
});
