<?php

declare(strict_types=1);

use App\Actions\Deployment\CreateDeploymentAction;
use App\Actions\Schedule\DispatchSchedulesAction;
use App\Data\Deployment\CreateDeploymentData;
use App\Enums\AgentAuthStatus;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\AgentNodeDesiredState;
use App\Enums\AgentNodeStatus;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/**
 * `log_bounds.runtime_max_bytes_per_day` of DeployProject (protocol revision
 * 4, optional): sent only while runtime log search is on.
 */
function runtimeWindowDeployment(): Deployment
{
    config(['sakala.deployments.simulate' => true]);
    Queue::fake();
    Http::fake([
        'api.github.com/repos/*/commits*' => Http::response([
            ['sha' => '3e91b22a2e560a9f42b9d0921ca9b66c94462e5d', 'commit' => ['message' => 'feat: runtime window']],
        ], 200),
    ]);
    $user = User::factory()->create();
    $project = Project::factory()->for($user)->create([
        'repository_url' => 'https://github.com/example/demo-app',
        'branch' => 'main',
    ]);

    return app(CreateDeploymentAction::class)->handle(
        project: $project,
        user: $user,
        data: new CreateDeploymentData(branch: 'main'),
    );
}

function runtimeWindowDeployCommand(Deployment $deployment): AgentCommand
{
    return AgentCommand::query()
        ->where('deployment_id', $deployment->id)
        ->where('type', AgentCommandType::DeployProject)
        ->sole();
}

test('with search off log_bounds carries exactly the three bounds', function (): void {
    $deployment = runtimeWindowDeployment();

    expect(runtimeWindowDeployCommand($deployment)->payload['log_bounds'])->toBe([
        'max_line_length' => 4096,
        'max_batch_lines' => 500,
        'max_total_bytes' => 10485760,
    ]);
});

test('with search on log_bounds adds the daily runtime window, and effective resources do not change', function (): void {
    config(['sakala.runtime_log_search.enabled' => true, 'sakala.runtime_log_search.daily_bytes' => 65536]);

    $deployment = runtimeWindowDeployment();

    expect(runtimeWindowDeployCommand($deployment)->payload['log_bounds'])->toBe([
        'max_line_length' => 4096,
        'max_batch_lines' => 500,
        'max_total_bytes' => 10485760,
        'runtime_max_bytes_per_day' => 65536,
    ])->and($deployment->fresh()->effective_resources['log_bounds'])->toBe([
        'max_line_length' => 4096,
        'max_batch_lines' => 500,
        'max_total_bytes' => 10485760,
    ]);
});

test('poll serialises the runtime window fixture as the agent expects it', function (): void {
    $fixture = agentCommandFixture('deploy-project-runtime-log-window');
    $node = AgentNode::factory()->create([
        'auth_status' => AgentAuthStatus::Active,
        'status' => AgentNodeStatus::Ready,
        'protocol_version' => 4,
        'desired_state' => AgentNodeDesiredState::Active,
        'capabilities' => ['docker-runtime', 'project-inspection', 'dockerfile-build', 'railpack-info', 'railpack-build', 'caddy-file-routing', 'runtime-log-window'],
        'token_hash' => hash_hmac('sha256', 'window-token', (string) config('app.key')),
    ]);
    $project = Project::factory()->create();
    $deployment = Deployment::factory()->for($project)->create(['sequence' => 1]);
    $payload = $fixture['payload'];
    $payload['environment'] = array_map(static fn (string $value): string => Crypt::encryptString($value), $payload['environment']);
    AgentCommand::factory()->create([
        'type' => AgentCommandType::DeployProject,
        'status' => AgentCommandStatus::Pending,
        'project_id' => $project->id,
        'deployment_id' => $deployment->id,
        'agent_node_id' => $node->id,
        'payload' => $payload,
    ]);

    $this->withHeaders(['Authorization' => 'Bearer window-token', 'X-Agent-Id' => $node->agent_id])
        ->getJson('/api/agent/v1/commands')
        ->assertOk()
        ->assertJsonPath('data.0.payload.log_bounds', $fixture['payload']['log_bounds'])
        ->assertJsonPath('data.0.payload.log_bounds.runtime_max_bytes_per_day', 4194304);
});

test('a RunJob copies the bounds without the runtime window', function (): void {
    enableWorkersAndSchedules();
    config(['sakala.runtime_log_search.enabled' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-11-24 10:15:20', 'UTC'));
    ['team' => $team, 'project' => $project] = workerProject();
    $live = deployLive($project, $team['owner']);
    scheduleFor($project, [
        'cron_expression' => '*/15 * * * *',
        'next_run_at' => CarbonImmutable::parse('2026-11-24 10:15:00', 'UTC'),
    ]);

    app(DispatchSchedulesAction::class)->handle();

    $runJob = AgentCommand::query()->where('type', AgentCommandType::RunJob)->sole();

    expect(deployPayloadOf($live)['log_bounds'])->toHaveKey('runtime_max_bytes_per_day')
        ->and($runJob->payload['log_bounds'])->toBe([
            'max_line_length' => 4096,
            'max_batch_lines' => 500,
            'max_total_bytes' => 10485760,
        ]);
});

test('pilot limits describe runtime log search', function (): void {
    $this->actingAs(User::factory()->create(), 'web')
        ->getJson('/api/v1/app/pilot-limits')
        ->assertOk()
        ->assertJsonPath('data.runtime_log_search', [
            'enabled' => false,
            'retention_days' => 7,
            'daily_bytes' => 4194304,
            'max_window_days' => 7,
        ]);

    config(['sakala.runtime_log_search.enabled' => true, 'sakala.runtime_log_search.daily_bytes' => '65536']);

    $this->getJson('/api/v1/app/pilot-limits')
        ->assertJsonPath('data.runtime_log_search.enabled', true)
        ->assertJsonPath('data.runtime_log_search.daily_bytes', 65536);
});
