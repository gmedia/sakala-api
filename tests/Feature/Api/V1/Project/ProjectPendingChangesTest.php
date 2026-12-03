<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\RuntimeStatus;
use App\Models\DatabaseAttachment;
use App\Models\Deployment;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Models\ProjectProcess;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Project\DeploymentConfigSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::fake([
        'api.github.com/repos/*/commits*' => Http::response([
            ['sha' => '5b7c2a9d0e1f23456789abcdef0123456789abcd', 'commit' => ['message' => 'feat: pending changes']],
        ], 200),
    ]);
});

/**
 * A team project with two variables, served by a deployment made from its
 * current configuration, with the given user signed in.
 *
 * @return array{project: Project, team: array{workspace: Workspace, owner: User, member: User, viewer: User, outsider: User, admin: User}}
 */
function pendingServedProject(array $attributes = [], string $role = 'member'): array
{
    $team = databaseTeam(['max_replicas' => 3]);
    $project = Project::factory()->inWorkspace($team['workspace'])->create([
        'runtime_status' => RuntimeStatus::Running,
        'branch' => 'main',
        ...$attributes,
    ]);
    EnvironmentVariable::factory()->for($project)->create(['key' => 'API_URL', 'encrypted_value' => 'https://api.test']);
    EnvironmentVariable::factory()->for($project)->create(['key' => 'TOKEN', 'encrypted_value' => 'secret-value-1', 'is_secret' => true]);
    $project->refreshEnvironmentFingerprint();
    $project->save();

    pendingServe($project);
    test()->actingAs($team[$role], 'web');

    return ['project' => $project->refresh(), 'team' => $team];
}

/** A succeeded deployment made from the project's current configuration, serving it. */
function pendingServe(Project $project, int $sequence = 6): Deployment
{
    $project->refresh();
    $deployment = Deployment::factory()->for($project)->create([
        'status' => DeploymentStatus::Succeeded,
        'sequence' => $sequence,
        'config_fingerprint' => $project->deploymentConfigFingerprint(),
        'config_snapshot' => DeploymentConfigSnapshot::forProject($project, $project->environmentVariables()->get()),
    ]);
    $project->update(['active_deployment_id' => $deployment->id]);

    return $deployment;
}

function pendingChanges(Project $project): TestResponse
{
    return test()->getJson("/api/v1/app/projects/{$project->id}")->assertOk();
}

function pendingVariableUrl(Project $project, ?EnvironmentVariable $variable = null): string
{
    return $variable === null
        ? route('api.v1.app.projects.environment-variables.store', $project)
        : route('api.v1.app.projects.environment-variables.update', [$project, $variable]);
}

function pendingVariable(Project $project, string $key): EnvironmentVariable
{
    return $project->environmentVariables()->where('key', $key)->firstOrFail();
}

// ─── Nothing pending ─────────────────────────────────────────────────────────

test('nothing is pending while the active deployment runs the current configuration', function (): void {
    ['project' => $project] = pendingServedProject();

    pendingChanges($project)
        ->assertJsonPath('data.redeploy_required', false)
        ->assertJsonPath('data.pending_changes', null);
});

test('nothing is pending without an active deployment', function (): void {
    ['project' => $project] = pendingServedProject();
    $project->update(['active_deployment_id' => null, 'runtime_status' => RuntimeStatus::Stopped]);
    $this->patchJson("/api/v1/app/projects/{$project->id}", ['build_command' => 'npm run build'])->assertOk();

    pendingChanges($project)->assertJsonPath('data.pending_changes', null);
});

test('a deployment from before snapshots keeps the plain notice', function (): void {
    ['project' => $project] = pendingServedProject();
    $project->activeDeployment->update(['config_snapshot' => null]);

    $this->patchJson("/api/v1/app/projects/{$project->id}", ['build_command' => 'npm run build'])->assertOk();

    pendingChanges($project)
        ->assertJsonPath('data.redeploy_required', true)
        ->assertJsonPath('data.pending_changes', null);
});

test('a snapshot of another version is not compared', function (): void {
    ['project' => $project] = pendingServedProject();
    $deployment = $project->activeDeployment;
    $deployment->update(['config_snapshot' => [...$deployment->config_snapshot, 'version' => DeploymentConfigSnapshot::VERSION + 1]]);

    $this->patchJson("/api/v1/app/projects/{$project->id}", ['build_command' => 'npm run build'])->assertOk();

    pendingChanges($project)->assertJsonPath('data.pending_changes', null);
});

test('a snapshot of version 1, signed without the project, is read as none', function (): void {
    ['project' => $project] = pendingServedProject();
    $deployment = $project->activeDeployment;
    $deployment->update(['config_snapshot' => [...$deployment->config_snapshot, 'version' => 1]]);

    $this->patchJson("/api/v1/app/projects/{$project->id}", ['build_command' => 'npm run build'])->assertOk();

    pendingChanges($project)
        ->assertJsonPath('data.redeploy_required', true)
        ->assertJsonPath('data.pending_changes', null);
});

test('nothing nameable keeps the plain notice after workers are turned off with a process deployed', function (): void {
    config(['sakala.workers.enabled' => true]);
    ['project' => $project] = pendingServedProject();
    ProjectProcess::factory()->for($project)->create(['name' => 'queue', 'command' => 'php artisan queue:work']);
    $project->refreshProcessesFingerprint();
    $project->save();
    pendingServe($project, 7);

    config(['sakala.workers.enabled' => false]);

    pendingChanges($project)
        ->assertJsonPath('data.redeploy_required', true)
        ->assertJsonPath('data.pending_changes', null);
});

test('nothing nameable keeps the plain notice after Valkey is turned off with a store deployed', function (): void {
    enableValkey();
    ['project' => $project, 'team' => $team] = pendingServedProject();
    attachValkey(valkeyIn($team['workspace'], valkeyNode()), $project);
    pendingServe($project, 7);

    enableValkey(false);

    pendingChanges($project)
        ->assertJsonPath('data.redeploy_required', true)
        ->assertJsonPath('data.pending_changes', null);
});

// ─── Variables ───────────────────────────────────────────────────────────────

test('variables added, changed, and removed are named, sorted, with the deployment they differ from', function (): void {
    ['project' => $project] = pendingServedProject();

    $this->postJson(pendingVariableUrl($project), ['key' => 'NEW_B', 'value' => 'b'])->assertCreated();
    $this->postJson(pendingVariableUrl($project), ['key' => 'NEW_A', 'value' => 'a'])->assertCreated();
    $this->patchJson(pendingVariableUrl($project, pendingVariable($project, 'TOKEN')), ['value' => 'secret-value-2'])->assertOk();
    $this->deleteJson(route('api.v1.app.projects.environment-variables.destroy', [$project, pendingVariable($project, 'API_URL')]))
        ->assertNoContent();

    pendingChanges($project)
        ->assertJsonPath('data.redeploy_required', true)
        ->assertJsonPath('data.pending_changes', [
            'deployment_id' => $project->active_deployment_id,
            'deployment_sequence' => 6,
            'variables' => ['added' => ['NEW_A', 'NEW_B'], 'changed' => ['TOKEN'], 'removed' => ['API_URL']],
            'settings' => [],
            'processes' => ['added' => [], 'changed' => [], 'removed' => []],
            'resources' => [],
        ]);
});

test('a variable changed back is no longer listed, and is_secret alone never is', function (): void {
    ['project' => $project] = pendingServedProject();
    $token = pendingVariable($project, 'TOKEN');

    $this->patchJson(pendingVariableUrl($project, $token), ['value' => 'secret-value-2'])->assertOk();
    $this->patchJson(pendingVariableUrl($project, pendingVariable($project, 'API_URL')), ['value' => 'https://other.test'])->assertOk();
    $this->patchJson(pendingVariableUrl($project, $token), ['value' => 'secret-value-1', 'is_secret' => false])->assertOk();

    pendingChanges($project)->assertJsonPath('data.pending_changes.variables', [
        'added' => [], 'changed' => ['API_URL'], 'removed' => [],
    ]);
});

test('values never appear in the snapshot or the response', function (): void {
    ['project' => $project] = pendingServedProject();
    $this->patchJson(pendingVariableUrl($project, pendingVariable($project, 'TOKEN')), ['value' => 'secret-value-2'])->assertOk();

    $stored = json_encode($project->activeDeployment->fresh()->config_snapshot, JSON_THROW_ON_ERROR);

    expect($stored)->toContain('TOKEN')
        ->not->toContain('secret-value-1')
        ->not->toContain('https://api.test');

    pendingChanges($project)
        ->assertJsonPath('data.pending_changes.variables.changed', ['TOKEN'])
        ->assertDontSee('secret-value-1')
        ->assertDontSee('secret-value-2')
        ->assertDontSee('config_snapshot');

    $this->getJson("/api/v1/app/projects/{$project->id}/deployments/{$project->active_deployment_id}")
        ->assertOk()
        ->assertDontSee('config_snapshot');
});

test('the same variable and process in two projects never give the same part', function (): void {
    config(['sakala.workers.enabled' => true]);
    ['project' => $first] = pendingServedProject();
    ['project' => $second] = pendingServedProject();

    foreach ([$first, $second] as $project) {
        ProjectProcess::factory()->for($project)->create(['name' => 'queue', 'command' => 'php artisan queue:work']);
    }

    $snapshot = static fn (Project $project): array => DeploymentConfigSnapshot::forProject(
        $project->refresh(),
        $project->environmentVariables()->get(),
    );

    $a = $snapshot($first);
    $b = $snapshot($second);

    expect(array_keys($a['variables']))->toBe(['API_URL', 'TOKEN'])
        ->and(array_keys($b['variables']))->toBe(['API_URL', 'TOKEN'])
        ->and($a['variables']['TOKEN'])->not->toBe($b['variables']['TOKEN'])
        ->and($a['variables']['API_URL'])->not->toBe($b['variables']['API_URL'])
        ->and($a['processes']['queue'])->not->toBe($b['processes']['queue'])
        // Within one project the same configuration still gives the same parts.
        ->and($snapshot($first))->toBe($a);
});

test('rotating APP_KEY names every variable once, and no setting or resource', function (): void {
    ['project' => $project, 'team' => $team] = pendingServedProject(['build_command' => 'npm run build']);
    attachDatabase(databaseIn($team['workspace'], databaseNode()), $project);
    pendingServe($project, 7);

    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

    pendingChanges($project)
        ->assertJsonPath('data.redeploy_required', true)
        ->assertJsonPath('data.pending_changes.variables', ['added' => [], 'changed' => ['API_URL', 'TOKEN'], 'removed' => []])
        ->assertJsonPath('data.pending_changes.settings', [])
        ->assertJsonPath('data.pending_changes.resources', []);
});

// ─── Settings ────────────────────────────────────────────────────────────────

test('settings are kept as they are, not signed', function (): void {
    ['project' => $project] = pendingServedProject(['build_command' => 'npm run build', 'replicas' => 2]);

    expect($project->activeDeployment->config_snapshot['settings'])->toBe([
        'branch' => 'main',
        'port' => $project->effectivePort(),
        'build_command' => 'npm run build',
        'start_command' => $project->start_command,
        'release_command' => null,
        'root_directory' => $project->root_directory,
        'replicas' => 2,
    ]);
});

test('each deploy-relevant setting is named', function (array $changes, array $expected): void {
    ['project' => $project] = pendingServedProject(['build_command' => 'npm run build']);

    $this->patchJson("/api/v1/app/projects/{$project->id}", $changes)->assertOk();

    pendingChanges($project)
        ->assertJsonPath('data.pending_changes.settings', $expected)
        ->assertJsonPath('data.pending_changes.variables', ['added' => [], 'changed' => [], 'removed' => []]);
})->with([
    'branch' => [['branch' => 'develop'], ['branch']],
    'port' => [['configured_port' => 8080], ['port']],
    'build command' => [['build_command' => 'pnpm build'], ['build_command']],
    'start command' => [['start_command' => 'node server.js'], ['start_command']],
    'release command' => [['release_command' => 'php artisan migrate --force'], ['release_command']],
    'root directory' => [['root_directory' => 'apps/web'], ['root_directory']],
    'replicas' => [['replicas' => 2], ['replicas']],
    'several, in a fixed order' => [['replicas' => 2, 'branch' => 'develop', 'build_command' => null], ['branch', 'build_command', 'replicas']],
]);

test('a newly detected port is named while no port is configured', function (): void {
    ['project' => $project] = pendingServedProject(['detected_port' => 3000]);

    $project->update(['detected_port' => 8080]);

    pendingChanges($project)->assertJsonPath('data.pending_changes.settings', ['port']);
});

test('settings the next deployment does not receive are never named', function (): void {
    ['project' => $project] = pendingServedProject();

    $this->patchJson("/api/v1/app/projects/{$project->id}", ['name' => 'Renamed', 'auto_deploy' => false])->assertOk();
    $this->patchJson("/api/v1/app/projects/{$project->id}", ['build_command' => 'npm run build'])->assertOk();

    pendingChanges($project)->assertJsonPath('data.pending_changes.settings', ['build_command']);
});

// ─── Resources ───────────────────────────────────────────────────────────────

test('a database attached, rotated, replaced, and detached is named by its change', function (): void {
    ['project' => $project, 'team' => $team] = pendingServedProject();
    $node = databaseNode();
    $database = databaseIn($team['workspace'], $node);

    $this->postJson("/api/v1/app/workspaces/{$team['workspace']->id}/databases/{$database->id}/attachments/{$project->id}")
        ->assertCreated();

    pendingChanges($project)->assertJsonPath('data.pending_changes.resources', [['type' => 'database', 'change' => 'attached']]);

    // Served with it attached, then the password rotates.
    pendingServe($project, 7);
    $database->update(['password' => 'rotated-password-value']);
    $project->refreshDatabaseFingerprint();
    $project->save();

    pendingChanges($project)
        ->assertJsonPath('data.pending_changes.deployment_sequence', 7)
        ->assertJsonPath('data.pending_changes.resources', [['type' => 'database', 'change' => 'updated']]);

    // Another database instead.
    DatabaseAttachment::query()->where('project_id', $project->id)->delete();
    attachDatabase(databaseIn($team['workspace'], $node), $project->refresh());

    pendingChanges($project)->assertJsonPath('data.pending_changes.resources', [['type' => 'database', 'change' => 'replaced']]);

    // None at all.
    DatabaseAttachment::query()->where('project_id', $project->id)->delete();
    $project->refresh()->refreshDatabaseFingerprint();
    $project->save();

    pendingChanges($project)->assertJsonPath('data.pending_changes.resources', [['type' => 'database', 'change' => 'detached']]);
});

test('a bucket attached is named after the database', function (): void {
    ['project' => $project, 'team' => $team] = pendingServedProject();
    attachDatabase(databaseIn($team['workspace'], databaseNode()), $project);
    attachBucket(bucketIn($team['workspace'], storageNode()), $project->refresh());

    pendingChanges($project)->assertJsonPath('data.pending_changes.resources', [
        ['type' => 'database', 'change' => 'attached'],
        ['type' => 'bucket', 'change' => 'attached'],
    ]);
});

test('a Valkey store is named only while Valkey is on', function (bool $enabled): void {
    enableValkey($enabled);
    ['project' => $project, 'team' => $team] = pendingServedProject();
    attachValkey(valkeyIn($team['workspace'], valkeyNode()), $project);
    $project->refresh()->update(['build_command' => 'npm run build']);

    pendingChanges($project)->assertJsonPath(
        'data.pending_changes.resources',
        $enabled ? [['type' => 'valkey', 'change' => 'attached']] : [],
    );
})->with(['on' => true, 'off' => false]);

// ─── Worker processes ────────────────────────────────────────────────────────

test('worker processes are named while workers are on, and left out while off', function (bool $enabled): void {
    config(['sakala.workers.enabled' => $enabled]);
    ['project' => $project] = pendingServedProject();
    $existing = ProjectProcess::factory()->for($project)->create(['name' => 'queue', 'command' => 'php artisan queue:work']);
    $project->refreshProcessesFingerprint();
    $project->save();
    pendingServe($project, 7);

    $existing->update(['command' => 'php artisan queue:work --tries=3']);
    ProjectProcess::factory()->for($project)->create(['name' => 'mailer', 'command' => 'php artisan mail:work']);
    $project->refreshProcessesFingerprint();
    $project->update(['build_command' => 'npm run build']);

    pendingChanges($project)
        ->assertJsonPath('data.pending_changes.processes', $enabled
            ? ['added' => ['mailer'], 'changed' => ['queue'], 'removed' => []]
            : ['added' => [], 'changed' => [], 'removed' => []])
        ->assertJsonPath('data.pending_changes.settings', ['build_command']);
})->with(['on' => true, 'off' => false]);

// ─── Deploying ───────────────────────────────────────────────────────────────

test('a deployment stores the snapshot of the configuration it was created with, so nothing is pending after it', function (): void {
    ['project' => $project] = pendingServedProject();
    $this->patchJson(pendingVariableUrl($project, pendingVariable($project, 'TOKEN')), ['value' => 'secret-value-2'])->assertOk();

    $id = $this->postJson("/api/v1/app/projects/{$project->id}/deployments", ['branch' => 'main'])
        ->assertCreated()
        ->json('data.id');

    $deployment = Deployment::query()->findOrFail($id);
    $project->refresh();

    expect($deployment->config_snapshot)
        ->toBe(DeploymentConfigSnapshot::forProject($project, $project->environmentVariables()->get()))
        ->and(array_keys($deployment->config_snapshot['variables']))->toBe(['API_URL', 'TOKEN']);

    $deployment->update(['status' => DeploymentStatus::Succeeded]);
    $project->update(['active_deployment_id' => $deployment->id]);

    pendingChanges($project)->assertJsonPath('data.pending_changes', null);
});

// ─── Access ──────────────────────────────────────────────────────────────────

test('a viewer reads the same names, and an outsider reads nothing', function (): void {
    ['project' => $project, 'team' => $team] = pendingServedProject(role: 'viewer');
    $project->update(['build_command' => 'npm run build', 'config_changed_at' => now()]);

    pendingChanges($project)->assertJsonPath('data.pending_changes.settings', ['build_command']);

    $this->actingAs($team['outsider'], 'web')
        ->getJson("/api/v1/app/projects/{$project->id}")
        ->assertForbidden()
        ->assertDontSee('pending_changes');
});

test('the project list does not carry pending changes', function (): void {
    ['project' => $project] = pendingServedProject();
    $this->patchJson("/api/v1/app/projects/{$project->id}", ['build_command' => 'npm run build'])->assertOk();

    $this->getJson('/api/v1/app/projects')
        ->assertOk()
        ->assertDontSee('pending_changes');
});
