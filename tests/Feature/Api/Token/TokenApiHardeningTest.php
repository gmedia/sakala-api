<?php

declare(strict_types=1);

use App\Enums\DeploymentBuildMode;
use App\Enums\DeploymentStatus;
use App\Enums\RuntimeStatus;
use App\Enums\WorkspaceRole;
use App\Models\Deployment;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Rules\PageNumber;
use App\Support\Project\DeploymentConfigSnapshot;
use App\Support\Project\VariableBuildPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * Hardening of the token API after its independent security review: which
 * variable names a token may write, that no answer confirms a guess of a
 * secret, and that malformed input is a 422 and never a 500.
 */

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    tokenApiSetUp();
    Queue::fake();
});

/** The value the serving deployment runs with. */
const HARDENING_SECRET = 'correct-horse-battery';

/**
 * A project served by a deployment made from its current configuration, with
 * one secret, and a token with every scope.
 *
 * @return array{user: User, workspace: Workspace, project: Project, deployment: Deployment, variable: EnvironmentVariable, token: string}
 */
function hardeningServed(string $key = 'DB_PASSWORD'): array
{
    $user = User::factory()->create();
    $workspace = teamWorkspace($user);
    $project = Project::factory()->inWorkspace($workspace, $user)->create(['branch' => 'main', 'runtime_status' => RuntimeStatus::Running]);
    $variable = EnvironmentVariable::factory()->for($project)->create(['key' => $key, 'encrypted_value' => HARDENING_SECRET, 'is_secret' => true]);
    $project->refreshEnvironmentFingerprint();
    $project->save();

    $deployment = hardeningServe($project, 1);

    return [
        'user' => $user,
        'workspace' => $workspace,
        'project' => $project->refresh(),
        'deployment' => $deployment,
        'variable' => $variable,
        'token' => issueApiToken($user, $workspace)->plainTextToken,
    ];
}

/** A succeeded deployment made from the project's current configuration, serving it. */
function hardeningServe(Project $project, int $sequence): Deployment
{
    $project->refresh();
    $deployment = Deployment::factory()->for($project)->create([
        'status' => DeploymentStatus::Succeeded,
        'branch' => 'main',
        'sequence' => $sequence,
        'config_fingerprint' => $project->deploymentConfigFingerprint(),
        'config_snapshot' => DeploymentConfigSnapshot::forProject($project, $project->environmentVariables()->get()),
    ]);
    $project->update(['active_deployment_id' => $deployment->id]);

    return $deployment;
}

/** What the token API and the Console say about the project's pending deploy. */
function hardeningPending(object $test, array $served, bool $console = false): array
{
    $response = $console
        ? $test->actingAs($served['user'], 'web')->getJson("/api/v1/app/projects/{$served['project']->id}")
        : tokenApiCall($test, $served['token'], 'GET', "/api/token/v1/projects/{$served['project']->id}");
    $response->assertOk();

    return ['redeploy_required' => $response->json('data.redeploy_required'), 'pending_changes' => $response->json('data.pending_changes')];
}

// ─── Names a token may not write ─────────────────────────────────────────────

dataset('reserved variable names', [
    'builder setting' => ['RAILPACK_START_CMD'],
    'any other builder setting' => ['RAILPACK_SOMETHING_NEW'],
    'toolchain manager' => ['MISE_ENV'],
    'loader' => ['LD_PRELOAD'],
    'loader audit' => ['LD_AUDIT'],
    'loader path' => ['LD_LIBRARY_PATH'],
    'bash startup file' => ['BASH_ENV'],
    'sh startup file' => ['ENV'],
    'command lookup' => ['PATH'],
    'node' => ['NODE_OPTIONS'],
    'npm, which sets NODE_OPTIONS' => ['NPM_CONFIG_NODE_OPTIONS'],
    'python startup' => ['PYTHONSTARTUP'],
    'python modules' => ['PYTHONPATH'],
    'perl' => ['PERL5OPT'],
    'ruby' => ['RUBYOPT'],
    'java' => ['JAVA_TOOL_OPTIONS'],
    'php' => ['PHP_INI_SCAN_DIR'],
    'frankenphp' => ['FRANKENPHP_CONFIG'],
    'dotnet' => ['DOTNET_STARTUP_HOOKS'],
    'flask application' => ['FLASK_APP'],
    'cgo flags' => ['CGO_LDFLAGS'],
]);

test('a token cannot create, change, or delete a variable that decides what runs', function (string $key): void {
    $served = hardeningServed();
    $uri = "/api/token/v1/projects/{$served['project']->id}/environment-variables";

    tokenApiCall($this, $served['token'], 'POST', $uri, ['key' => $key, 'value' => 'x'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'TOKEN_VARIABLE_RESERVED')
        ->assertJsonPath('key', $key)
        ->assertJsonValidationErrors('key');

    expect(EnvironmentVariable::query()->where('key', $key)->exists())->toBeFalse();

    // Set in the Console, it is still out of a token's reach.
    $existing = EnvironmentVariable::factory()->for($served['project'])->create(['key' => $key, 'encrypted_value' => 'from-console', 'is_secret' => false]);

    foreach ([['PATCH', ['value' => 'x']], ['PATCH', ['is_secret' => true]], ['DELETE', []]] as [$method, $body]) {
        tokenApiCall($this, $served['token'], $method, "{$uri}/{$existing->id}", $body)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'TOKEN_VARIABLE_RESERVED');
    }

    expect($existing->fresh()?->encrypted_value)->toBe('from-console')
        ->and($existing->fresh()?->is_secret)->toBeFalse();
})->with('reserved variable names');

test('the Console still writes those names', function (): void {
    $served = hardeningServed();
    $uri = "/api/v1/app/projects/{$served['project']->id}/environment-variables";
    $this->actingAs($served['user'], 'web');

    foreach (['RAILPACK_START_CMD', 'NODE_OPTIONS'] as $key) {
        $id = $this->postJson($uri, ['key' => $key, 'value' => 'x'])->assertCreated()->json('data.id');
        $this->patchJson("{$uri}/{$id}", ['value' => 'y'])->assertOk();
        $this->deleteJson("{$uri}/{$id}")->assertNoContent();
    }
});

test('a token still writes ordinary names that only look similar', function (string $key): void {
    $served = hardeningServed();

    tokenApiCall($this, $served['token'], 'POST', "/api/token/v1/projects/{$served['project']->id}/environment-variables", ['key' => $key, 'value' => 'x'])->assertCreated();
})->with(['APP_ENV', 'NODE_ENV', 'PATH_PREFIX', 'GIT_SHA', 'NPM_TOKEN', 'PYTHONUNBUFFERED', 'DOTNET_ENVIRONMENT', 'FLASK_ENV', 'MIX_ENV', 'MY_RAILPACK_NOTE', 'ENVIRONMENT']);

test('a viewer gets 403 for a reserved name, not the rule', function (): void {
    $served = hardeningServed();
    $viewer = User::factory()->create();
    addWorkspaceMember($served['workspace'], $viewer, WorkspaceRole::Viewer);
    $token = issueApiToken($viewer, $served['workspace'])->plainTextToken;

    tokenApiCall($this, $token, 'POST', "/api/token/v1/projects/{$served['project']->id}/environment-variables", ['key' => 'LD_PRELOAD', 'value' => 'x'])->assertForbidden();
});

// ─── A guess of a secret is never confirmed ──────────────────────────────────

test('a written secret answers the same whether or not it is the deployed value', function (string $guess): void {
    $served = hardeningServed();
    $this->travel(5)->seconds();

    tokenApiCall($this, $served['token'], 'PATCH', "/api/token/v1/projects/{$served['project']->id}/environment-variables/{$served['variable']->id}", ['value' => $guess])
        ->assertOk()
        ->assertJsonPath('data.redeploy_required', true);

    expect(hardeningPending($this, $served))->toBe([
        'redeploy_required' => true,
        'pending_changes' => [
            'deployment_id' => $served['deployment']->id,
            'deployment_sequence' => 1,
            'variables' => ['added' => [], 'changed' => ['DB_PASSWORD'], 'removed' => []],
            'settings' => [],
            'processes' => ['added' => [], 'changed' => [], 'removed' => []],
            'resources' => [],
        ],
    ]);
})->with(['wrong guess' => 'nope', 'right guess' => HARDENING_SECRET]);

test('a guess sent as a readable value, or after deleting the secret, is not confirmed either', function (string $guess): void {
    $served = hardeningServed();
    $uri = "/api/token/v1/projects/{$served['project']->id}/environment-variables";

    tokenApiCall($this, $served['token'], 'PATCH', "{$uri}/{$served['variable']->id}", ['value' => $guess, 'is_secret' => false])
        ->assertOk()->assertJsonPath('data.redeploy_required', true);
    expect(hardeningPending($this, $served)['pending_changes']['variables']['changed'])->toBe(['DB_PASSWORD']);

    tokenApiCall($this, $served['token'], 'DELETE', "{$uri}/{$served['variable']->id}")->assertNoContent();
    expect(hardeningPending($this, $served)['pending_changes']['variables']['removed'])->toBe(['DB_PASSWORD']);

    tokenApiCall($this, $served['token'], 'POST', $uri, ['key' => 'DB_PASSWORD', 'value' => $guess])
        ->assertCreated()->assertJsonPath('data.redeploy_required', true);
    expect(hardeningPending($this, $served)['pending_changes']['variables']['changed'])->toBe(['DB_PASSWORD']);
})->with(['wrong guess' => 'nope', 'right guess' => HARDENING_SECRET]);

test('a guess is not confirmed for a deployment without a snapshot or fingerprint', function (array $attributes): void {
    $served = hardeningServed();
    $served['deployment']->update($attributes);
    $this->travel(5)->seconds();

    tokenApiCall($this, $served['token'], 'PATCH', "/api/token/v1/projects/{$served['project']->id}/environment-variables/{$served['variable']->id}", ['value' => HARDENING_SECRET])
        ->assertOk()
        ->assertJsonPath('data.redeploy_required', true);

    expect(hardeningPending($this, $served))->toBe(['redeploy_required' => true, 'pending_changes' => null]);
})->with([
    'no snapshot' => [['config_snapshot' => null]],
    'neither' => [['config_snapshot' => null, 'config_fingerprint' => null]],
]);

test('the project\'s updated_at moves on every token write, so it does not confirm a guess', function (string $guess): void {
    $served = hardeningServed();
    $before = $served['project']->fresh()?->updated_at;
    $this->travel(5)->seconds();

    tokenApiCall($this, $served['token'], 'PATCH', "/api/token/v1/projects/{$served['project']->id}/environment-variables/{$served['variable']->id}", ['value' => $guess])->assertOk();

    expect($served['project']->fresh()?->updated_at->greaterThan($before))->toBeTrue();
})->with(['wrong guess' => 'nope', 'right guess' => HARDENING_SECRET]);

test('a new deployment clears what the token wrote before it, and the next write counts again', function (): void {
    $served = hardeningServed();
    $uri = "/api/token/v1/projects/{$served['project']->id}/environment-variables/{$served['variable']->id}";

    tokenApiCall($this, $served['token'], 'PATCH', $uri, ['value' => 'new-value'])->assertOk();
    hardeningServe($served['project'], 2);

    expect(hardeningPending($this, $served))->toBe(['redeploy_required' => false, 'pending_changes' => null]);

    // Only the flag: nothing was written.
    tokenApiCall($this, $served['token'], 'PATCH', $uri, ['is_secret' => true])->assertOk()->assertJsonPath('data.redeploy_required', false);
    tokenApiCall($this, $served['token'], 'PATCH', $uri, ['value' => 'new-value'])->assertOk()->assertJsonPath('data.redeploy_required', true);
});

test('a token still sees changes made in the Console, and none when there are none', function (): void {
    $served = hardeningServed();

    expect(hardeningPending($this, $served))->toBe(['redeploy_required' => false, 'pending_changes' => null]);

    $served['project']->update(['build_command' => 'npm run build']);

    $pending = hardeningPending($this, $served);
    expect($pending['redeploy_required'])->toBeTrue()
        ->and($pending['pending_changes']['settings'])->toBe(['build_command'])
        ->and($pending['pending_changes']['variables']['changed'])->toBe([]);
});

test('the Console keeps comparing values: writing the same value asks for no redeploy', function (): void {
    $served = hardeningServed();

    $this->actingAs($served['user'], 'web')
        ->patchJson("/api/v1/app/projects/{$served['project']->id}/environment-variables/{$served['variable']->id}", ['value' => HARDENING_SECRET])
        ->assertOk()
        ->assertJsonPath('data.redeploy_required', false);

    expect(hardeningPending($this, $served, console: true))->toBe(['redeploy_required' => false, 'pending_changes' => null]);
});

test('whether the next deployment reuses the image does not confirm a guess of a build-time secret', function (string $key, bool $viaToken, DeploymentBuildMode $mode): void {
    rollbackNode();
    ['team' => $team, 'project' => $project] = rollbackProject([$key => HARDENING_SECRET], ['root_directory' => null]);
    rollbackSucceed(rollbackDeploy($project, $team['owner'], ROLLBACK_OLD_COMMIT));
    // A plain server, where only some variables are read at build.
    expect(VariableBuildPolicy::everyVariableIsBuildTime($project->fresh()))->toBeFalse();
    $variable = EnvironmentVariable::query()->where('project_id', $project->id)->sole();
    $path = "projects/{$project->id}/environment-variables/{$variable->id}";

    // The deployed value itself: only an equality check could tell it from a wrong guess.
    $viaToken
        ? tokenApiCall($this, issueApiToken($team['owner'], $team['workspace'])->plainTextToken, 'PATCH', "/api/token/v1/{$path}", ['value' => HARDENING_SECRET])->assertOk()
        : $this->actingAs($team['owner'], 'web')->patchJson("/api/v1/app/{$path}", ['value' => HARDENING_SECRET])->assertOk();

    $next = rollbackSucceed(rollbackDeploy($project, $team['owner'], ROLLBACK_OLD_COMMIT));
    expect($next->build_mode)->toBe($mode);

    // Nothing written since: its image is reused again.
    expect(rollbackDeploy($project, $team['owner'], ROLLBACK_OLD_COMMIT)->build_mode)->toBe(DeploymentBuildMode::Reused);
})->with([
    'token, build-time variable' => ['VITE_LICENSE', true, DeploymentBuildMode::Built],
    'token, runtime variable' => ['DB_PASSWORD', true, DeploymentBuildMode::Reused],
    'Console, build-time variable' => ['VITE_LICENSE', false, DeploymentBuildMode::Reused],
]);

test('a rollback in between does not let the next deployment confirm a guess of a build-time secret', function (string $guess): void {
    rollbackNode();
    ['team' => $team, 'project' => $project] = rollbackProject(['VITE_LICENSE' => HARDENING_SECRET], ['root_directory' => null]);
    $token = issueApiToken($team['owner'], $team['workspace'])->plainTextToken;
    $first = rollbackSucceed(rollbackDeploy($project, $team['owner'], ROLLBACK_OLD_COMMIT));
    $variable = EnvironmentVariable::query()->where('project_id', $project->id)->sole();

    tokenApiCall($this, $token, 'PATCH', "/api/token/v1/projects/{$project->id}/environment-variables/{$variable->id}", ['value' => $guess])->assertOk();
    $second = rollbackSucceed(rollbackDeploy($project, $team['owner'], ROLLBACK_OLD_COMMIT));

    // Back to the first version, and back again to that rollback: both carry its build fingerprint.
    foreach ([$first, $second, 'rollback'] as $target) {
        $target = $target === 'rollback' ? $rollback : $target;
        $id = tokenApiCall($this, $token, 'POST', "/api/token/v1/projects/{$project->id}/deployments/{$target->id}/rollback")->assertCreated()->json('data.id');
        $done = rollbackSucceed(Deployment::query()->findOrFail($id));
        $rollback = $target->is($first) ? $done : $rollback;
    }

    expect(rollbackDeploy($project, $team['owner'], ROLLBACK_OLD_COMMIT)->build_mode)->toBe(DeploymentBuildMode::Built);
})->with(['wrong guess' => 'nope', 'right guess' => HARDENING_SECRET]);

test('what the Console writes over a token\'s value is not compared with it either', function (string $secret, bool $recreate): void {
    $served = hardeningServed();
    tokenApiCall($this, $served['token'], 'PATCH', "/api/token/v1/projects/{$served['project']->id}/environment-variables/{$served['variable']->id}", ['value' => 'guess'])->assertOk();
    hardeningServe($served['project'], 2);

    $uri = "/api/v1/app/projects/{$served['project']->id}/environment-variables";
    $this->actingAs($served['user'], 'web');
    $before = $served['project']->fresh()?->updated_at;
    $this->travel(5)->seconds();

    if ($recreate) {
        $this->deleteJson("{$uri}/{$served['variable']->id}")->assertNoContent();
        $this->postJson($uri, ['key' => 'DB_PASSWORD', 'value' => $secret])->assertCreated();
    } else {
        $this->patchJson("{$uri}/{$served['variable']->id}", ['value' => $secret])->assertOk();
    }

    $pending = hardeningPending($this, $served);
    expect($served['project']->fresh()?->updated_at->greaterThan($before))->toBeTrue()
        ->and($pending['redeploy_required'])->toBeTrue()
        ->and($pending['pending_changes']['variables']['changed'])->toBe(['DB_PASSWORD']);
})->with(['another value' => 'real-secret', 'the guessed value' => 'guess'])->with(['changed' => false, 'deleted and added again' => true]);

// ─── Malformed input ─────────────────────────────────────────────────────────

test('a malformed cursor is a 422 on logs and events', function (string $path, string $cursor): void {
    $served = hardeningServed();
    $uri = "/api/token/v1/projects/{$served['project']->id}/deployments/{$served['deployment']->id}/{$path}";

    tokenApiCall($this, $served['token'], 'GET', "{$uri}?cursor=".urlencode($cursor))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('cursor');
})->with(['logs', 'events'])->with([
    'not a cursor' => 'not-a-cursor',
    'another keyset' => fn (): string => (new Cursor(['recorded_at' => '2026-12-22 03:00:00', 'id' => 1]))->encode(),
    'no id' => fn (): string => (new Cursor(['sequence' => 1]))->encode(),
    'a string' => fn (): string => (new Cursor(['sequence' => 'x', 'id' => 1]))->encode(),
    'an array' => fn (): string => (new Cursor(['sequence' => [1], 'id' => 1]))->encode(),
]);

test('an Idempotency-Key that is not UTF-8 is a 422', function (): void {
    $served = hardeningServed();

    tokenApiCall($this, $served['token'], 'POST', "/api/token/v1/projects/{$served['project']->id}/deployments", ['branch' => 'main'], ['Idempotency-Key' => "key-\xff"])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('Idempotency-Key');
});

test('a variable value or branch that is not UTF-8 is a 422', function (): void {
    $served = hardeningServed();
    $base = "/api/token/v1/projects/{$served['project']->id}";
    $send = function (string $method, string $uri, array $form) use ($served): TestResponse {
        auth()->forgetGuards();

        return $this->flushHeaders()->withToken($served['token'])->call($method, $uri, $form, server: $this->transformHeadersToServerVars(['Accept' => 'application/json']));
    };

    $send('POST', "{$base}/environment-variables", ['key' => 'LABEL', 'value' => "\xff", 'is_secret' => '0'])->assertUnprocessable()->assertJsonValidationErrors('value');
    $send('PATCH', "{$base}/environment-variables/{$served['variable']->id}", ['value' => "\xff"])->assertUnprocessable()->assertJsonValidationErrors('value');
    $send('POST', "{$base}/deployments", ['branch' => "\xff"])->assertUnprocessable()->assertJsonValidationErrors('branch');
});

test('a page beyond any list is a 422', function (string $path, int $perPage): void {
    $served = hardeningServed();
    $uri = '/api/token/v1/'.str_replace('{project}', $served['project']->id, $path);

    tokenApiCall($this, $served['token'], 'GET', "{$uri}?page=9223372036854775807")->assertUnprocessable()->assertJsonValidationErrors('page');
    tokenApiCall($this, $served['token'], 'GET', "{$uri}?page=".PageNumber::MAX.'&per_page='.$perPage)->assertOk()->assertJsonCount(0, 'data');
})->with([['projects', 50], ['projects/{project}/deployments', 6]]);

test('text PostgreSQL cannot store is a 422 in a filter', function (string $query): void {
    $served = hardeningServed();

    tokenApiCall($this, $served['token'], 'GET', '/api/token/v1/'.str_replace('{project}', $served['project']->id, $query))->assertUnprocessable();
})->with([
    'slug, not UTF-8' => 'projects?slug=%ff',
    'log search, not UTF-8' => 'projects/{project}/runtime-logs?q=%ff',
]);
