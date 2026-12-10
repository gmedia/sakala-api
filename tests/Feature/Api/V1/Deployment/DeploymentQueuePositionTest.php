<?php

declare(strict_types=1);

use App\Enums\AgentNodeStatus;
use App\Enums\DeploymentBuildMode;
use App\Enums\DeploymentStatus;
use App\Models\AgentNode;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/*
 * `queue_position` of DeploymentResource (ADR-026 irisan A4): where a queued
 * deployment stands in the build queue of its node, for every account.
 */

beforeEach(function (): void {
    $this->node = idleSleepNode();
    $this->owner = User::factory()->create();
    $this->project = Project::factory()->for($this->owner)->create(['branch' => 'main']);
});

/** A deployment of another account's project on $node, created $minutesAgo minutes ago. */
function queueDeployment(AgentNode $node, DeploymentStatus $status, int $minutesAgo, array $attributes = []): Deployment
{
    return Deployment::factory()->for(Project::factory()->create())->create([
        'agent_node_id' => $node->id,
        'status' => $status,
        'sequence' => 1,
        'created_at' => now()->subMinutes($minutesAgo),
        ...$attributes,
    ]);
}

function queuePositionOf(object $test, Project $project, Deployment $deployment): mixed
{
    return $test->actingAs($project->user, 'web')
        ->getJson("/api/v1/app/projects/{$project->id}/deployments/{$deployment->id}")
        ->assertOk()
        ->json('data.queue_position');
}

test('a queued deployment counts the builds of its node ahead of it, from every account', function (): void {
    $this->freezeTime();
    // Ahead: one building, one cloning, one queued, all older and on this node.
    queueDeployment($this->node, DeploymentStatus::Building, 9);
    queueDeployment($this->node, DeploymentStatus::Cloning, 8);
    queueDeployment($this->node, DeploymentStatus::Queued, 7);
    // Not ahead: past its build, reusing an image, held for its inspection,
    // finished, on another node, unassigned, or created later.
    queueDeployment($this->node, DeploymentStatus::Deploying, 6);
    queueDeployment($this->node, DeploymentStatus::Queued, 6, ['build_mode' => DeploymentBuildMode::Reused]);
    queueDeployment($this->node, DeploymentStatus::Queued, 6, ['awaiting_inspection_until' => now()->addMinutes(5)]);
    queueDeployment($this->node, DeploymentStatus::Succeeded, 6);
    queueDeployment(AgentNode::factory()->create(), DeploymentStatus::Building, 6);
    queueDeployment($this->node, DeploymentStatus::Queued, 6, ['agent_node_id' => null]);

    $mine = Deployment::factory()->for($this->project)->create([
        'agent_node_id' => $this->node->id,
        'status' => DeploymentStatus::Queued,
        'sequence' => 1,
        'created_at' => now()->subMinutes(5),
    ]);
    queueDeployment($this->node, DeploymentStatus::Queued, 1);

    $this->actingAs($this->owner, 'web')
        ->getJson("/api/v1/app/projects/{$this->project->id}/deployments/{$mine->id}")
        ->assertOk()
        ->assertJsonPath('data.queue_state', 'assigned')
        ->assertJsonPath('data.queue_position', 4);
});

test('the first in line is position 1, and ties in the same second go by ID', function (): void {
    $this->freezeTime();
    $mine = Deployment::factory()->for($this->project)->create([
        'agent_node_id' => $this->node->id,
        'status' => DeploymentStatus::Queued,
        'sequence' => 1,
    ]);

    expect(queuePositionOf($this, $this->project, $mine))->toBe(1);

    // Created in the same second, but later: its UUIDv7 sorts after this one.
    $later = queueDeployment($this->node, DeploymentStatus::Queued, 0);

    expect(strcmp($mine->id, $later->id))->toBeLessThan(0)
        ->and(queuePositionOf($this, $this->project, $mine))->toBe(1)
        ->and(queuePositionOf($this, $later->project, $later))->toBe(2);
});

test('a deployment that is not waiting in a node queue has no position', function (string $case): void {
    $attributes = match ($case) {
        'building' => ['status' => DeploymentStatus::Building],
        'succeeded' => ['status' => DeploymentStatus::Succeeded],
        'waiting for a node' => ['agent_node_id' => null],
        'node offline' => [],
        'waiting for inspection' => ['awaiting_inspection_until' => now()->addMinutes(5)],
    };

    if ($case === 'node offline') {
        $this->node->update(['status' => AgentNodeStatus::Offline]);
    }

    $deployment = Deployment::factory()->for($this->project)->create([
        'agent_node_id' => $this->node->id,
        'status' => DeploymentStatus::Queued,
        'sequence' => 1,
        ...$attributes,
    ]);

    expect(queuePositionOf($this, $this->project, $deployment))->toBeNull();
})->with(['building', 'succeeded', 'waiting for a node', 'node offline', 'waiting for inspection']);

test('creating a deployment answers with its position', function (): void {
    // A node the scheduler picks for a build.
    $this->node->update(['capabilities' => ['docker-runtime', 'dockerfile-build', 'railpack-build', 'caddy-file-routing']]);
    queueDeployment($this->node, DeploymentStatus::Building, 2);
    Http::fake([
        'api.github.com/repos/*/commits*' => Http::response([
            ['sha' => '0123456789abcdef0123456789abcdef01234567', 'commit' => ['message' => 'feat: antre']],
        ], 200),
        '*' => Http::response([], 404),
    ]);
    $this->actingAs($this->owner, 'web')
        ->postJson("/api/v1/app/projects/{$this->project->id}/deployments", ['branch' => 'main'])
        ->assertCreated()
        ->assertJsonPath('data.queue_state', 'assigned')
        ->assertJsonPath('data.queue_position', 2);
});

test('listing deployments counts every position in one query, however many rows wait', function (): void {
    $queriesFor = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->owner, 'web')->getJson("/api/v1/app/projects/{$this->project->id}/deployments")->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    queueDeployment($this->node, DeploymentStatus::Building, 30);
    Deployment::factory()->for($this->project)->create(['agent_node_id' => $this->node->id, 'status' => DeploymentStatus::Queued, 'sequence' => 1, 'created_at' => now()->subMinutes(20)]);
    $one = $queriesFor();

    foreach (range(2, 5) as $sequence) {
        Deployment::factory()->for($this->project)->create([
            'agent_node_id' => $this->node->id,
            'status' => DeploymentStatus::Queued,
            'sequence' => $sequence,
            'created_at' => now()->subMinutes(20 - $sequence),
        ]);
    }

    expect($queriesFor())->toBe($one);

    $positions = $this->actingAs($this->owner, 'web')
        ->getJson("/api/v1/app/projects/{$this->project->id}/deployments")
        ->json('data.*.queue_position');

    // Newest first: sequence 5 waits behind the build and the four older ones.
    expect($positions)->toBe([6, 5, 4, 3, 2]);
});

test('a list without any queued deployment spends no query on positions', function (): void {
    Deployment::factory()->for($this->project)->create(['agent_node_id' => $this->node->id, 'status' => DeploymentStatus::Succeeded, 'sequence' => 1]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($this->owner, 'web')
        ->getJson("/api/v1/app/projects/{$this->project->id}/deployments")
        ->assertOk()
        ->assertJsonPath('data.0.queue_position', null);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($queries->filter(fn (string $sql): bool => str_contains($sql, '"agent_node_id" in'))->count())->toBe(0);
});
