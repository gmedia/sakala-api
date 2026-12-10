<?php

declare(strict_types=1);

use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\RuntimeStatus;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\LimitProfile;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/*
 * A wake the node has not finished yet holds the containers it starts
 * (Project::scopeHoldingContainers()), for every workspace: the project
 * still reads `sleeping` until the agent completes the WakeProject.
 */

beforeEach(function (): void {
    Queue::fake();
    Http::fake([
        'api.github.com/repos/*/commits*' => Http::response([
            ['sha' => '0123456789abcdef0123456789abcdef01234567', 'commit' => ['message' => 'feat: bangun']],
        ], 200),
        '*' => Http::response([], 404),
    ]);

    $this->node = idleSleepNode();
    $this->owner = User::factory()->create();
    $this->workspace = $this->owner->personalWorkspace()->firstOrFail();
    // Two running containers for the whole workspace, one of them taken.
    $profile = LimitProfile::factory()->create(['max_active_containers' => 2, 'max_active_deployments' => 5, 'max_projects' => 10]);
    $this->workspace->update(['limit_profile_id' => $profile->id]);
    idleSleepProject($this->node, ['workspace_id' => $this->workspace->id], owner: $this->owner);
});

function slotSleeping(Workspace $workspace, User $owner, AgentNode $node): Project
{
    [$project] = sleepingIdleProject($node, ['workspace_id' => $workspace->id], owner: $owner);

    return $project;
}

test('regression: two wakes in one workspace cannot both take its last slot before the node answers', function (): void {
    $first = slotSleeping($this->workspace, $this->owner, $this->node);
    $second = slotSleeping($this->workspace, $this->owner, $this->node);

    $this->actingAs($this->owner, 'web')->postJson("/api/v1/app/projects/{$first->id}/wake")->assertStatus(202);

    expect($first->fresh()->runtime_status)->toBe(RuntimeStatus::Sleeping);

    $this->actingAs($this->owner, 'web')->postJson("/api/v1/app/projects/{$second->id}/wake")
        ->assertStatus(409)
        ->assertJsonPath('code', 'PROJECT_WAKE_LIMIT_EXCEEDED')
        ->assertJsonPath('current', 2);

    // The sleeping page gets the same answer, without counts.
    auth()->forgetGuards();
    $this->postJson("/api/v1/public/projects/{$second->slug}/wake")
        ->assertStatus(409)
        ->assertJsonMissingPath('current');

    expect(AgentCommand::query()->where('type', AgentCommandType::WakeProject)->count())->toBe(1);
});

test('regression: a wake the node has not finished holds its slot against a deployment', function (): void {
    $waking = slotSleeping($this->workspace, $this->owner, $this->node);
    $fresh = Project::factory()->inWorkspace($this->workspace, $this->owner)->create(['branch' => 'main']);

    $this->actingAs($this->owner, 'web')->postJson("/api/v1/app/projects/{$waking->id}/wake")->assertStatus(202);

    $this->actingAs($this->owner, 'web')->postJson("/api/v1/app/projects/{$fresh->id}/deployments", ['branch' => 'main'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'ACTIVE_CONTAINER_LIMIT_EXCEEDED')
        ->assertJsonPath('current', 2);

    // The usage the Console shows counts it too.
    $this->actingAs($this->owner, 'web')->getJson('/api/v1/app/pilot-limits')
        ->assertOk()
        ->assertJsonPath('data.quotas.current_active_containers_count', 2);
});

test('a wake that failed or expired gives the slot back', function (AgentCommandStatus $ended): void {
    $first = slotSleeping($this->workspace, $this->owner, $this->node);
    $second = slotSleeping($this->workspace, $this->owner, $this->node);
    $this->actingAs($this->owner, 'web')->postJson("/api/v1/app/projects/{$first->id}/wake")->assertStatus(202);

    AgentCommand::query()->where('type', AgentCommandType::WakeProject)->update(['status' => $ended]);

    $this->actingAs($this->owner, 'web')->postJson("/api/v1/app/projects/{$second->id}/wake")->assertStatus(202);
})->with([
    'failed' => [AgentCommandStatus::Failed],
    'expired' => [AgentCommandStatus::Expired],
]);

test('a wake that succeeded is counted once, through the project it left running', function (): void {
    $first = slotSleeping($this->workspace, $this->owner, $this->node);
    $this->actingAs($this->owner, 'web')->postJson("/api/v1/app/projects/{$first->id}/wake")->assertStatus(202);

    // Running and the wake still open (the node reported the state first): one slot, not two.
    $first->update(['runtime_status' => RuntimeStatus::Running]);

    $this->actingAs($this->owner, 'web')->getJson('/api/v1/app/pilot-limits')
        ->assertJsonPath('data.quotas.current_active_containers_count', 2);
});
