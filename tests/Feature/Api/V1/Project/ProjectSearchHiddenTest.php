<?php

declare(strict_types=1);

use App\Actions\Project\UpdateProjectAction;
use App\Data\Project\UpdateProjectData;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\DeploymentStatus;
use App\Enums\RuntimeStatus;
use App\Enums\WorkspaceRole;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Services\Project\SearchHiddenRouteSync;
use App\Support\Project\WorkloadAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/*
 * "Sembunyikan dari mesin pencari": the project setting, the command that
 * takes it to a running or sleeping project, and what an older agent sees.
 */

const SEARCH_HIDDEN_NODE_CAPABILITIES = [...ROLLBACK_CAPABILITIES, AgentCommandType::SEARCH_HIDDEN_CAPABILITY];

beforeEach(function (): void {
    $this->node = databaseNode(overrides: ['capabilities' => SEARCH_HIDDEN_NODE_CAPABILITIES]);
    $this->user = User::factory()->create();
    $this->project = Project::factory()->for($this->user)->create();
});

/** Gives the test's project a deployment its node serves. */
function servedOn(object $test, RuntimeStatus $status = RuntimeStatus::Running): Deployment
{
    $deployment = Deployment::factory()->for($test->project)->create([
        'agent_node_id' => $test->node->id, 'status' => DeploymentStatus::Succeeded, 'sequence' => 1,
    ]);
    $test->project->update(['active_deployment_id' => $deployment->id, 'runtime_status' => $status]);

    return $deployment;
}

function setSearchHidden(object $test, mixed $hidden)
{
    return $test->actingAs($test->user, 'web')
        ->patchJson("/api/v1/app/projects/{$test->project->id}", ['search_hidden' => $hidden]);
}

/** @return Collection<int, AgentCommand> */
function searchHiddenCommands(Project $project): Collection
{
    return AgentCommand::query()->where('project_id', $project->id)
        ->where('type', AgentCommandType::UpdateProjectSearchHidden)->orderBy('created_at')->orderBy('id')->get();
}

/** A command of the test's project, pinned to its node. */
function searchCommand(object $test, AgentCommandType $type, ?string $deploymentId, AgentCommandStatus $status = AgentCommandStatus::Pending, array $payload = []): AgentCommand
{
    return AgentCommand::factory()->create([
        'type' => $type, 'status' => $status, 'project_id' => $test->project->id, 'deployment_id' => $deploymentId,
        'agent_node_id' => $test->node->id, 'payload' => $payload, 'expires_at' => null,
    ]);
}

test('a change reaches a running and a sleeping project without a deployment', function (RuntimeStatus $status): void {
    servedOn($this, $status);

    setSearchHidden($this, true)->assertOk()
        ->assertJsonPath('data.search_hidden', true)
        ->assertJsonPath('data.search_hiding_supported', true)
        ->assertJsonPath('data.redeploy_required', false);

    $command = searchHiddenCommands($this->project)->sole();
    $fixture = customDomainFixture('commands/update-project-search-hidden.json');
    $polled = polledCommand($this->node, $command);
    expect($polled['type'])->toBe($fixture['command']['type'])
        ->and($polled['project_id'])->toBe($this->project->id)
        ->and($polled['payload'])->toBe($fixture['command']['payload']);
    expect(Deployment::query()->where('project_id', $this->project->id)->count())->toBe(1);

    // The value is read when the node polls, so a change before that needs no second command.
    setSearchHidden($this, false)->assertOk()->assertJsonPath('data.search_hidden', false);
    expect(searchHiddenCommands($this->project))->toHaveCount(1)
        ->and(polledCommand($this->node, $command)['payload'])->toBe(['search_hidden' => false]);
})->with([RuntimeStatus::Running, RuntimeStatus::Sleeping]);

test('the same value and other settings send nothing', function (): void {
    servedOn($this);

    setSearchHidden($this, false)->assertOk();
    $this->actingAs($this->user, 'web')->patchJson("/api/v1/app/projects/{$this->project->id}", ['name' => 'Baru'])->assertOk();

    expect(searchHiddenCommands($this->project))->toBeEmpty();
});

test('without a workload the setting waits for the first deployment, which carries it', function (): void {
    setSearchHidden($this, true)->assertOk()->assertJsonPath('data.search_hidden', true);
    expect(searchHiddenCommands($this->project))->toBeEmpty();

    $deployment = Deployment::factory()->for($this->project)->create(['agent_node_id' => $this->node->id]);
    $deploy = searchCommand($this, AgentCommandType::DeployProject, $deployment->id, payload: ['environment' => []]);
    expect(polledCommand($this->node, $deploy)['payload']['search_hidden'])->toBeTrue();
});

test('a change during a deployment is sent after it, the first one too', function (AgentCommandStatus $status): void {
    $deployment = Deployment::factory()->for($this->project)->create(['agent_node_id' => $this->node->id]);
    searchCommand($this, AgentCommandType::DeployProject, $deployment->id, $status);

    setSearchHidden($this, true)->assertOk();

    expect(searchHiddenCommands($this->project)->sole()->agent_node_id)->toBe($this->node->id);
})->with([AgentCommandStatus::Pending, AgentCommandStatus::Claimed, AgentCommandStatus::Running]);

test('every command that writes the route carries the setting, as in the agent fixture', function (AgentCommandType $type): void {
    $deployment = servedOn($this);
    $this->project->update(['search_hidden' => true]);
    $command = searchCommand($this, $type, $deployment->id);

    $fixture = customDomainFixture('commands/wake-project-search-hidden.json');
    expect(polledCommand($this->node, $command)['payload']['search_hidden'])->toBe($fixture['payload']['search_hidden']);
})->with([AgentCommandType::WakeProject, AgentCommandType::RestartProject, AgentCommandType::SleepProject]);

test('a node without the capability gets the payload it always got and no update', function (): void {
    $this->node->update(['capabilities' => ROLLBACK_CAPABILITIES]);
    $deployment = servedOn($this);

    setSearchHidden($this, true)->assertUnprocessable()->assertJsonValidationErrors('search_hidden');
    expect($this->project->refresh()->search_hidden)->toBeFalse();

    // A class seat's project, or one hidden before the agent was rolled back.
    $this->project->update(['search_hidden' => true]);
    $wake = searchCommand($this, AgentCommandType::WakeProject, $deployment->id);
    expect(polledCommand($this->node, $wake)['payload'])->not->toHaveKey('search_hidden');

    $this->actingAs($this->user, 'web')->getJson("/api/v1/app/projects/{$this->project->id}")->assertOk()
        ->assertJsonPath('data.search_hidden', true)
        ->assertJsonPath('data.search_hiding_supported', false);

    // Sending the value back unchanged, and allowing indexing, always work.
    setSearchHidden($this, true)->assertOk();
    setSearchHidden($this, false)->assertOk();
    expect(searchHiddenCommands($this->project))->toBeEmpty();
});

test('before the first deployment any node the project may run on decides whether it is supported', function (): void {
    $show = fn () => $this->actingAs($this->user, 'web')->getJson("/api/v1/app/projects/{$this->project->id}")->assertOk();

    $show()->assertJsonPath('data.search_hiding_supported', true);
    AgentNode::query()->update(['capabilities' => ROLLBACK_CAPABILITIES]);
    $show()->assertJsonPath('data.search_hiding_supported', false);
});

test('only true and false are accepted, and only from someone who may change the project', function (): void {
    foreach (['ya', null, []] as $value) {
        setSearchHidden($this, $value)->assertUnprocessable()->assertJsonValidationErrors('search_hidden');
    }

    $viewer = User::factory()->create();
    addWorkspaceMember($this->project->workspace, $viewer, WorkspaceRole::Viewer);
    $this->actingAs($viewer, 'web')->patchJson("/api/v1/app/projects/{$this->project->id}", ['search_hidden' => true])->assertForbidden();
    expect($this->project->refresh()->search_hidden)->toBeFalse();
});

test('a change between the poll and the claim is sent once the node reports the old value', function (): void {
    servedOn($this);
    setSearchHidden($this, true)->assertOk();
    $command = searchHiddenCommands($this->project)->sole();
    pollAs($this->node);
    setSearchHidden($this, false)->assertOk();
    claimedByNode($command);

    $complete = customDomainFixture('commands/update-project-search-hidden.json')['complete'];
    $this->withHeaders(databaseNodeHeaders($this->node))
        ->postJson("/api/agent/v1/commands/{$command->id}/complete", $complete)->assertNoContent();

    $second = searchHiddenCommands($this->project)->last();
    expect($second->id)->not->toBe($command->id)
        ->and(polledCommand($this->node, $second)['payload'])->toBe(['search_hidden' => false]);

    claimedByNode($second);
    $this->withHeaders(databaseNodeHeaders($this->node))
        ->postJson("/api/agent/v1/commands/{$second->id}/complete", ['result' => ['status' => 'unchanged', 'search_hidden' => false]])->assertNoContent();
    expect(searchHiddenCommands($this->project))->toHaveCount(2);
});

test('an update for a project the node has no route for is not sent again', function (): void {
    servedOn($this);
    setSearchHidden($this, true)->assertOk();
    $command = claimedByNode(searchHiddenCommands($this->project)->sole());

    $this->withHeaders(databaseNodeHeaders($this->node))
        ->postJson("/api/agent/v1/commands/{$command->id}/complete", ['result' => ['status' => 'no_route', 'search_hidden' => false]])->assertNoContent();

    expect(searchHiddenCommands($this->project))->toHaveCount(1);
});

test('a failed update is sent again a minute later, a limited number of times', function (): void {
    servedOn($this);
    setSearchHidden($this, true)->assertOk();
    Log::spy();

    for ($attempt = 1; $attempt <= SearchHiddenRouteSync::MAX_RETRIES + 1; $attempt++) {
        $commands = searchHiddenCommands($this->project);
        expect($commands)->toHaveCount($attempt);
        $command = claimedByNode($commands->last());
        $this->withHeaders(databaseNodeHeaders($this->node))
            ->postJson("/api/agent/v1/commands/{$command->id}/fail", ['error_code' => 'runtime_error', 'error_message' => 'Reload refused.'])
            ->assertNoContent();
        $this->travel(SearchHiddenRouteSync::RETRY_DELAY_SECONDS + 1)->seconds();
        $this->node->update(['last_seen_at' => now()]);
    }

    expect(searchHiddenCommands($this->project))->toHaveCount(SearchHiddenRouteSync::MAX_RETRIES + 1);
    Log::shouldHaveReceived('error')->once();
});

test('a project of a class seat starts hidden, and its participant may show it', function (): void {
    config(['sakala.learn.enabled' => true]);
    Queue::fake();
    Notification::fake();
    Http::fake();
    $teacher = User::factory()->create();
    $classroom = learnClassroom($teacher, learnHost($teacher));
    $token = learnJoinToken($teacher, $classroom);
    $this->actingAs($this->user, 'web')->postJson("/api/v1/app/classroom-invites/{$token}/accept")->assertCreated();
    $seat = $this->user->workspaces()->where('type', 'class_seat')->firstOrFail();
    $body = ['name' => 'Tugas', 'repository_url' => 'https://github.com/sakala/tugas', 'branch' => 'main'];

    $inSeat = $this->actingAs($this->user, 'web')->postJson('/api/v1/app/projects', [...$body, 'workspace_id' => $seat->id])->assertCreated()->json('data.id');
    $personal = $this->actingAs($this->user, 'web')->postJson('/api/v1/app/projects', $body)->assertCreated()->json('data.id');

    expect(Project::query()->findOrFail($inSeat)->search_hidden)->toBeTrue()
        ->and(Project::query()->findOrFail($personal)->search_hidden)->toBeFalse();

    $this->project = Project::query()->findOrFail($inSeat);
    setSearchHidden($this, false)->assertOk()->assertJsonPath('data.search_hidden', false);
});

test('of two overlapping changes the last one wins', function (): void {
    servedOn($this);
    $stale = Project::query()->findOrFail($this->project->id);
    setSearchHidden($this, true)->assertOk();

    // Loaded while the value was still false.
    app(UpdateProjectAction::class)->handle($stale, new UpdateProjectData(searchHidden: false), $this->user);

    expect($this->project->refresh()->search_hidden)->toBeFalse();
});

test('during the first deployment its node decides whether the option is supported', function (): void {
    $old = databaseNode(overrides: ['capabilities' => ROLLBACK_CAPABILITIES]);
    $deployment = Deployment::factory()->for($this->project)->create(['agent_node_id' => $old->id]);
    searchCommand($this, AgentCommandType::DeployProject, $deployment->id)->update(['agent_node_id' => $old->id]);

    setSearchHidden($this, true)->assertUnprocessable()->assertJsonValidationErrors('search_hidden');
});

test('an update whose lease ran out is sent again', function (): void {
    servedOn($this);
    setSearchHidden($this, true)->assertOk();
    $lost = claimedByNode(searchHiddenCommands($this->project)->sole());
    $lost->update(['lease_expires_at' => now()->subMinute()]);

    $this->artisan('agent:expire-commands')->assertSuccessful();

    expect($lost->refresh()->status)->not->toBe(AgentCommandStatus::Claimed)
        ->and(searchHiddenCommands($this->project)->where('status', AgentCommandStatus::Pending))->toHaveCount(1);
});

test('projects hidden before their node could do it are sent after the agent upgrade', function (): void {
    servedOn($this);
    $this->project->update(['search_hidden' => true]);
    Project::factory()->for($this->user)->create(['search_hidden' => true]); // no workload

    $this->node->update(['capabilities' => ROLLBACK_CAPABILITIES]);
    $this->artisan('projects:resend-search-hidden')->assertSuccessful();
    expect(AgentCommand::query()->where('type', AgentCommandType::UpdateProjectSearchHidden)->count())->toBe(0);

    $this->node->update(['capabilities' => SEARCH_HIDDEN_NODE_CAPABILITIES]);
    $this->artisan('projects:resend-search-hidden')->assertSuccessful();
    $this->artisan('projects:resend-search-hidden')->assertSuccessful();
    expect(AgentCommand::query()->where('type', AgentCommandType::UpdateProjectSearchHidden)->sole()->project_id)->toBe($this->project->id);
});

test('the migration hides the projects of existing class seats and no others', function (): void {
    config(['sakala.learn.enabled' => true]);
    Queue::fake();
    Notification::fake();
    Http::fake();
    $teacher = User::factory()->create();
    $classroom = learnClassroom($teacher, learnHost($teacher));
    $seat = learnJoin($this->user, learnJoinToken($teacher, $classroom));
    $inSeat = learnRunningProject($seat, $this->user);

    $migration = require database_path('migrations/2026_12_28_000001_add_search_hidden_to_projects_table.php');
    $migration->down();
    $migration->up();

    expect($inSeat->refresh()->search_hidden)->toBeTrue()
        ->and($this->project->refresh()->search_hidden)->toBeFalse();
});

test('resending many projects spaces them out per node, and a change made meanwhile does not wait its turn', function (): void {
    $this->freezeSecond();
    $projects = collect([$this->project]);
    servedOn($this);
    foreach ([1, 2] as $_) {
        $this->project = Project::factory()->for($this->user)->create();
        servedOn($this);
        $projects->push($this->project);
    }
    Project::query()->update(['search_hidden' => true]);
    $offsets = fn () => AgentCommand::query()->where('type', AgentCommandType::UpdateProjectSearchHidden)
        ->orderBy('available_at')->get()->map(fn (AgentCommand $command): int => (int) now()->diffInSeconds($command->available_at))->all();

    $this->artisan('projects:resend-search-hidden')->expectsOutputToContain('about 1 minute')->assertSuccessful();
    $spacing = SearchHiddenRouteSync::BULK_SPACING_SECONDS;
    expect($offsets())->toBe([0, $spacing, 2 * $spacing]);

    $last = AgentCommand::query()->where('type', AgentCommandType::UpdateProjectSearchHidden)->orderByDesc('available_at')->firstOrFail();
    $this->project = $projects->firstOrFail(fn (Project $project): bool => $project->id === $last->project_id);
    setSearchHidden($this, false)->assertOk();
    expect($offsets())->toBe([0, 0, $spacing]);
});

test('resending can name projects or take all, also ones that are shown again', function (): void {
    servedOn($this);
    $sent = fn (): int => AgentCommand::query()->where('type', AgentCommandType::UpdateProjectSearchHidden)->count();

    $this->artisan('projects:resend-search-hidden')->assertSuccessful();
    $this->project->update(['search_hidden' => true]);
    $this->artisan('projects:resend-search-hidden', ['--project' => ['bukan-proyek-ini']])->assertFailed();
    $this->artisan('projects:resend-search-hidden', ['--project' => ['']])->assertFailed();
    expect($sent())->toBe(0);
    $this->project->update(['search_hidden' => false]);

    $this->artisan('projects:resend-search-hidden', ['--project' => [$this->project->slug]])->assertSuccessful();
    expect(polledCommand($this->node, searchHiddenCommands($this->project)->sole())['payload'])->toBe(['search_hidden' => false]);

    AgentCommand::query()->delete();
    $this->artisan('projects:resend-search-hidden', ['--project' => [$this->project->id]])->assertSuccessful();
    expect($sent())->toBe(1);

    AgentCommand::query()->delete();
    $this->artisan('projects:resend-search-hidden', ['--all' => true])->assertSuccessful();
    expect($sent())->toBe(1);
});

test('each change is recorded with who made it, and other settings are not', function (): void {
    setSearchHidden($this, true)->assertOk();
    setSearchHidden($this, true)->assertOk();
    $this->actingAs($this->user, 'web')->patchJson("/api/v1/app/projects/{$this->project->id}", ['name' => 'Baru'])->assertOk();

    $event = AuditEvent::query()->where('action', WorkloadAudit::SEARCH_HIDDEN_UPDATED)->sole();
    expect($event->actor_id)->toBe((string) $this->user->id)
        ->and($event->subject_id)->toBe($this->project->id)
        ->and($event->metadata['search_hidden'])->toBeTrue();
});

test('a change made while the last retry waits goes out now, with all its own retries', function (): void {
    servedOn($this);
    $this->project->update(['search_hidden' => true]);
    app(SearchHiddenRouteSync::class)->sync($this->project, SearchHiddenRouteSync::MAX_RETRIES + 1, SearchHiddenRouteSync::RETRY_DELAY_SECONDS);

    setSearchHidden($this, false)->assertOk();

    $command = claimedByNode(searchHiddenCommands($this->project)->sole());
    expect($command->available_at->isFuture())->toBeFalse();
    $this->withHeaders(databaseNodeHeaders($this->node))
        ->postJson("/api/agent/v1/commands/{$command->id}/fail", ['error_code' => 'runtime_error', 'error_message' => 'Reload refused.'])
        ->assertNoContent();
    expect(searchHiddenCommands($this->project))->toHaveCount(2);
});
