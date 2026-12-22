<?php

declare(strict_types=1);

use App\Enums\ApiTokenScope;
use App\Enums\UserRole;
use App\Enums\WorkspaceRole;
use App\Models\Deployment;
use App\Models\EnvironmentVariable;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;

/*
 * Who reaches what on the token API (api #130, PR C): the scope of every
 * route, the role behind the token, the token's workspace, and every way a
 * token stops working. Each refusal is checked against the answer the
 * contract promises (docs/TOKEN_API.md).
 */

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    tokenApiSetUp();
    Queue::fake();
});

/** Statuses that mean the token itself was refused, whatever the route did next. */
const TOKEN_ACCESS_REFUSED = [401, 403, 404, 429];

/**
 * @return array{user: User, workspace: Workspace, subject: array{project: Project, deployment: Deployment, variable: EnvironmentVariable}}
 */
function tokenAccessWorld(WorkspaceRole $role = WorkspaceRole::Member): array
{
    $owner = User::factory()->create();
    $user = $role === WorkspaceRole::Owner ? $owner : User::factory()->create();
    $members = $role === WorkspaceRole::Owner ? [] : [[$user, $role]];
    $workspace = teamWorkspace($owner, $members);

    return ['user' => $user, 'workspace' => $workspace, 'subject' => tokenApiProject($owner, $workspace)];
}

// ─── Scope by endpoint ───────────────────────────────────────────────────────

test('a route refuses a token without its scope with 403 TOKEN_SCOPE_MISSING and names the scope', function (string $name): void {
    $endpoint = tokenApiEndpoints()[$name];
    $world = tokenAccessWorld();
    $others = array_values(array_filter(ApiTokenScope::cases(), static fn (ApiTokenScope $scope): bool => $scope !== $endpoint['scope']));
    $token = issueApiToken($world['user'], $world['workspace'], $others)->plainTextToken;

    tokenApiCall($this, $token, $endpoint['method'], tokenApiUri($endpoint['path'], $world['subject']), tokenApiBody($name))
        ->assertForbidden()
        ->assertExactJson([
            'message' => "Token ini tidak punya izin {$endpoint['scope']->value}. Buat token baru dengan izin itu di Console.",
            'code' => 'TOKEN_SCOPE_MISSING',
            'required_scopes' => [$endpoint['scope']->value],
        ]);
})->with(array_keys(array_filter(tokenApiEndpoints(), static fn (array $endpoint): bool => $endpoint['scope'] !== null)));

test('a route answers a token that holds only its scope', function (string $name): void {
    $endpoint = tokenApiEndpoints()[$name];
    $world = tokenAccessWorld();
    $scopes = $endpoint['scope'] === null ? [ApiTokenScope::ProjectsRead] : [$endpoint['scope']];
    $token = issueApiToken($world['user'], $world['workspace'], $scopes)->plainTextToken;

    $status = tokenApiCall($this, $token, $endpoint['method'], tokenApiUri($endpoint['path'], $world['subject']), tokenApiBody($name))->status();

    // Rollback of the live deployment and cancel of a finished one answer 409: past every gate.
    expect($status)->not->toBeIn(TOKEN_ACCESS_REFUSED)
        ->and($status)->toBeLessThan(500);
})->with(array_keys(tokenApiEndpoints()));

test('a scope value Sakala does not know, or the * wildcard of Sanctum, grants nothing', function (): void {
    $world = tokenAccessWorld();
    $issued = issueApiToken($world['user'], $world['workspace'], [ApiTokenScope::ProjectsRead]);
    $issued->token->forceFill(['abilities' => ['*', 'projects:write', 'deploy:all', 'projects:read']])->save();

    tokenApiCall($this, $issued->plainTextToken, 'GET', '/api/token/v1/projects')->assertOk();
    tokenApiCall($this, $issued->plainTextToken, 'POST', tokenApiUri('projects/{project}/deployments', $world['subject']), ['branch' => 'main'])
        ->assertForbidden()
        ->assertJsonPath('code', 'TOKEN_SCOPE_MISSING');

    expect(Deployment::query()->count())->toBe(1);
});

// ─── Role behind the token ───────────────────────────────────────────────────

test('a viewer\'s token reads but every change is refused by the role, without a code', function (string $name): void {
    $endpoint = tokenApiEndpoints()[$name];
    $world = tokenAccessWorld(WorkspaceRole::Viewer);
    // Written directly: the Console never issues `deploy` or `variables:write` to a viewer.
    $token = issueApiToken($world['user'], $world['workspace'])->plainTextToken;

    $response = tokenApiCall($this, $token, $endpoint['method'], tokenApiUri($endpoint['path'], $world['subject']), tokenApiBody($name));

    if ($endpoint['write'] && $endpoint['scope'] !== null) {
        $response->assertForbidden()->assertJsonMissingPath('code');
    } else {
        expect($response->status())->not->toBeIn(TOKEN_ACCESS_REFUSED);
    }
})->with(array_keys(tokenApiEndpoints()));

test('a member demoted after the token was made loses the write scopes at once and keeps reading', function (): void {
    $world = tokenAccessWorld();
    $token = issueApiToken($world['user'], $world['workspace'])->plainTextToken;
    $deploy = tokenApiUri('projects/{project}/deployments', $world['subject']);

    tokenApiCall($this, $token, 'POST', $deploy, ['branch' => 'main'])->assertCreated();

    WorkspaceMember::query()->where('workspace_id', $world['workspace']->id)->where('user_id', $world['user']->id)->update(['role' => WorkspaceRole::Viewer]);

    tokenApiCall($this, $token, 'POST', $deploy, ['branch' => 'main'])->assertForbidden()->assertJsonMissingPath('code');
    tokenApiCall($this, $token, 'GET', tokenApiUri('projects/{project}', $world['subject']))->assertOk();
    tokenApiCall($this, $token, 'GET', '/api/token/v1/token')
        ->assertOk()
        ->assertJsonPath('data.workspace.role', 'viewer')
        ->assertJsonPath('data.inactive_scopes', ['deploy', 'variables:write']);
});

// ─── Workspace binding ───────────────────────────────────────────────────────

test('a token reaches nothing of another workspace the same account belongs to, children included', function (string $name): void {
    $endpoint = tokenApiEndpoints()[$name];
    $user = User::factory()->create();
    $home = teamWorkspace($user);
    $other = teamWorkspace($user);
    $foreign = tokenApiProject($user, $other);
    $token = issueApiToken($user, $home)->plainTextToken;

    tokenApiCall($this, $token, $endpoint['method'], tokenApiUri($endpoint['path'], $foreign), tokenApiBody($name))
        ->assertForbidden()
        ->assertJsonMissingPath('code');

    expect(Deployment::query()->where('project_id', $foreign['project']->id)->count())->toBe(1)
        ->and(EnvironmentVariable::query()->whereKey($foreign['variable']->id)->value('encrypted_value'))->toBe($foreign['variable']->encrypted_value);
})->with(array_keys(array_filter(tokenApiEndpoints(), static fn (array $endpoint): bool => str_contains($endpoint['path'], '{project}'))));

test('a deployment or variable of another project is not found under a project the token reaches', function (string $name): void {
    $endpoint = tokenApiEndpoints()[$name];
    $user = User::factory()->create();
    $home = teamWorkspace($user);
    $own = tokenApiProject($user, $home);
    $foreign = tokenApiProject($user, teamWorkspace($user));
    $token = issueApiToken($user, $home)->plainTextToken;

    $mixed = ['project' => $own['project'], 'deployment' => $foreign['deployment'], 'variable' => $foreign['variable']];

    tokenApiCall($this, $token, $endpoint['method'], tokenApiUri($endpoint['path'], $mixed), tokenApiBody($name))
        ->assertNotFound();

    expect(EnvironmentVariable::query()->whereKey($foreign['variable']->id)->exists())->toBeTrue();
})->with(array_keys(array_filter(tokenApiEndpoints(), static fn (array $endpoint): bool => str_contains($endpoint['path'], '{deployment}') || str_contains($endpoint['path'], '{variable}'))));

test('the project list holds only the token\'s workspace', function (): void {
    $user = User::factory()->create();
    $home = teamWorkspace($user);
    $own = tokenApiProject($user, $home);
    $foreign = tokenApiProject($user, teamWorkspace($user));
    $token = issueApiToken($user, $home)->plainTextToken;

    tokenApiCall($this, $token, 'GET', '/api/token/v1/projects')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $own['project']->id);

    // Neither a slug nor a workspace parameter reaches past it.
    tokenApiCall($this, $token, 'GET', '/api/token/v1/projects?slug='.$foreign['project']->slug.'&workspace_id='.$foreign['project']->workspace_id)
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('a project moved out of the token\'s workspace is out of reach from the next request', function (): void {
    $user = User::factory()->create();
    $home = teamWorkspace($user);
    $subject = tokenApiProject($user, $home);
    $token = issueApiToken($user, $home)->plainTextToken;
    $uri = tokenApiUri('projects/{project}', $subject);

    tokenApiCall($this, $token, 'GET', $uri)->assertOk();

    $subject['project']->forceFill(['workspace_id' => teamWorkspace($user)->id])->save();

    tokenApiCall($this, $token, 'GET', $uri)->assertForbidden();
});

// ─── Admin ───────────────────────────────────────────────────────────────────

test('an admin\'s token gets no bypass on any project route of a workspace it is not bound to', function (string $name): void {
    $endpoint = tokenApiEndpoints()[$name];
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $stranger = User::factory()->create();
    $foreign = tokenApiProject($stranger, teamWorkspace($stranger));
    $token = issueApiToken($admin)->plainTextToken;

    tokenApiCall($this, $token, $endpoint['method'], tokenApiUri($endpoint['path'], $foreign), tokenApiBody($name))
        ->assertForbidden();

    expect(Deployment::query()->where('project_id', $foreign['project']->id)->count())->toBe(1);
})->with(array_keys(array_filter(tokenApiEndpoints(), static fn (array $endpoint): bool => str_contains($endpoint['path'], '{project}'))));

test('an admin\'s token gets 401 on admin and Console routes', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $token = issueApiToken($admin)->plainTextToken;

    tokenApiCall($this, $token, 'GET', '/api/v1/admin/users')->assertUnauthorized();
    tokenApiCall($this, $token, 'GET', '/api/agent/v1/agents')->assertUnauthorized();
    tokenApiCall($this, $token, 'GET', '/api/v1/app/api-tokens')->assertUnauthorized();
    tokenApiCall($this, $token, 'GET', '/api/token/v1/token')->assertOk();
});

// ─── A token that no longer works ────────────────────────────────────────────

test('a missing, unknown, expired, deleted, legacy, or orphaned token gets 401 TOKEN_INVALID', function (string $case): void {
    $world = tokenAccessWorld();
    $uri = tokenApiUri('projects/{project}', $world['subject']);
    $token = match ($case) {
        'missing' => null,
        'unknown' => 'skl_pat_'.str_repeat('a', 40).'00000000',
        'expired' => issueApiToken($world['user'], $world['workspace'], expiresAt: now()->subSecond())->plainTextToken,
        'deleted' => (static function () use ($world): string {
            $issued = issueApiToken($world['user'], $world['workspace']);
            $issued->token->delete();

            return $issued->plainTextToken;
        })(),
        'legacy without a workspace' => issueApiToken($world['user'], workspace: false)->plainTextToken,
        'made by Sanctum without workspace or expiry' => $world['user']->createToken('legacy')->plainTextToken,
        'owner left the workspace' => (static function () use ($world): string {
            $plain = issueApiToken($world['user'], $world['workspace'])->plainTextToken;
            WorkspaceMember::query()->where('workspace_id', $world['workspace']->id)->where('user_id', $world['user']->id)->delete();

            return $plain;
        })(),
    };

    auth()->forgetGuards();
    $this->flushHeaders();
    $request = $token === null ? $this : $this->withToken($token);

    $request->getJson($uri)
        ->assertUnauthorized()
        ->assertExactJson([
            'message' => 'Token tidak valid atau sudah berakhir. Buat token baru di Console.',
            'code' => 'TOKEN_INVALID',
        ]);
})->with(['missing', 'unknown', 'expired', 'deleted', 'legacy without a workspace', 'made by Sanctum without workspace or expiry', 'owner left the workspace']);

test('the Console session gets 401 TOKEN_INVALID on every token route', function (string $name): void {
    $endpoint = tokenApiEndpoints()[$name];
    $world = tokenAccessWorld();

    $this->actingAs($world['user'], 'web')
        ->json($endpoint['method'], tokenApiUri($endpoint['path'], $world['subject']), tokenApiBody($name))
        ->assertUnauthorized()
        ->assertJsonPath('code', 'TOKEN_INVALID');

    expect(Deployment::query()->count())->toBe(1)
        ->and(EnvironmentVariable::query()->count())->toBe(1);
})->with(array_keys(tokenApiEndpoints()));

test('with the flag off every token route answers 404, before any token is read', function (string $name): void {
    $endpoint = tokenApiEndpoints()[$name];
    $world = tokenAccessWorld();
    $token = issueApiToken($world['user'], $world['workspace'])->plainTextToken;
    config()->set('sakala.api_tokens.enabled', false);

    tokenApiCall($this, $token, $endpoint['method'], tokenApiUri($endpoint['path'], $world['subject']), tokenApiBody($name))
        ->assertNotFound();

    // Without a token too: a client learns the API is off, not that its token is bad.
    auth()->forgetGuards();
    $this->flushHeaders();
    $this->json($endpoint['method'], tokenApiUri($endpoint['path'], $world['subject']))->assertNotFound();

    expect(PersonalAccessToken::query()->count())->toBe(1);
})->with(array_keys(tokenApiEndpoints()));

test('the Console 401 keeps its shape without a code', function (): void {
    $this->getJson('/api/v1/app/projects')->assertUnauthorized()->assertJsonMissingPath('code');
});

// ─── Secrets ─────────────────────────────────────────────────────────────────

test('a token cannot reveal a secret value: there is no route, and lists never carry it', function (): void {
    $world = tokenAccessWorld(WorkspaceRole::Owner);
    $secret = EnvironmentVariable::factory()->for($world['subject']['project'])->create(['key' => 'DB_PASSWORD', 'encrypted_value' => 'hunter2-secret', 'is_secret' => true]);
    $token = issueApiToken($world['user'], $world['workspace'])->plainTextToken;

    // The Console's reveal route has no counterpart here: the path matches no route.
    tokenApiCall($this, $token, 'GET', tokenApiUri('projects/{project}/environment-variables', $world['subject'])."/{$secret->id}/value")
        ->assertNotFound();

    $list = tokenApiCall($this, $token, 'GET', tokenApiUri('projects/{project}/environment-variables', $world['subject']))->assertOk();

    expect($list->getContent())->not->toContain('hunter2-secret')
        ->and(collect($list->json('data'))->firstWhere('key', 'DB_PASSWORD'))->not->toHaveKey('value');

    // Writing a secret is allowed; the answer never echoes it.
    $created = tokenApiCall($this, $token, 'POST', tokenApiUri('projects/{project}/environment-variables', $world['subject']), ['key' => 'API_KEY', 'value' => 'from-ci-secret', 'is_secret' => true])
        ->assertCreated();

    expect($created->getContent())->not->toContain('from-ci-secret');
});

test('a token cannot open a stored secret by clearing its flag; it must send a new value', function (): void {
    $world = tokenAccessWorld(WorkspaceRole::Owner);
    $secret = EnvironmentVariable::factory()->for($world['subject']['project'])->create(['key' => 'DB_PASSWORD', 'encrypted_value' => 'hunter2-secret', 'is_secret' => true]);
    $token = issueApiToken($world['user'], $world['workspace'], [ApiTokenScope::VariablesWrite])->plainTextToken;
    $uri = tokenApiUri('projects/{project}/environment-variables', $world['subject'])."/{$secret->id}";

    $refused = tokenApiCall($this, $token, 'PATCH', $uri, ['is_secret' => false])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('is_secret');

    expect($refused->getContent())->not->toContain('hunter2-secret')
        ->and($secret->fresh()?->is_secret)->toBeTrue();

    tokenApiCall($this, $token, 'PATCH', $uri, ['is_secret' => false, 'value' => 'public-now'])
        ->assertOk()
        ->assertJsonPath('data.value', 'public-now');

    // The Console session, which can reveal the value anyway, keeps doing it in one step.
    $secret->update(['is_secret' => true, 'encrypted_value' => 'hunter2-secret']);
    auth()->forgetGuards();
    $this->flushHeaders()->actingAs($world['user'], 'web')
        ->patchJson("/api/v1/app/projects/{$world['subject']['project']->id}/environment-variables/{$secret->id}", ['is_secret' => false])
        ->assertOk();
});

test('a token cannot manage tokens, databases, buckets, or workspaces through the Console routes', function (): void {
    $world = tokenAccessWorld(WorkspaceRole::Owner);
    $token = issueApiToken($world['user'], $world['workspace'])->plainTextToken;

    tokenApiCall($this, $token, 'POST', '/api/v1/app/api-tokens', ['name' => 'x', 'workspace_id' => $world['workspace']->id, 'scopes' => ['deploy']])->assertUnauthorized();
    tokenApiCall($this, $token, 'DELETE', '/api/v1/app/api-tokens')->assertUnauthorized();
    tokenApiCall($this, $token, 'GET', "/api/v1/app/workspaces/{$world['workspace']->id}")->assertUnauthorized();

    expect(PersonalAccessToken::query()->count())->toBe(1);
});
