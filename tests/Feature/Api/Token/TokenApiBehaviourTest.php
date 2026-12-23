<?php

declare(strict_types=1);

use App\Actions\Deployment\RecordRollbackAction;
use App\Enums\ApiTokenScope;
use App\Enums\DeploymentStatus;
use App\Enums\WorkspaceRole;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\DeploymentLog;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\User;
use App\Support\ApiToken\ApiTokenAudit;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;

/*
 * What the token API answers (api #130, PR C): the token itself, the
 * project list, rate limits, Idempotency-Key, and the `api_token.used` audit.
 */

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    tokenApiSetUp();
    Queue::fake();
});

// ─── /token ──────────────────────────────────────────────────────────────────

test('GET /token describes the token, its workspace and role, and the account, never the secret or the last IP', function (): void {
    $owner = User::factory()->create(['username' => 'budi', 'name' => 'Budi Santoso']);
    $workspace = teamWorkspace($owner, attributes: ['name' => 'Tim Kampus', 'slug' => 'tim-kampus']);
    $issued = issueApiToken($owner, $workspace, [ApiTokenScope::ProjectsRead, ApiTokenScope::Deploy], now()->addDays(7));

    $response = tokenApiCall($this, $issued->plainTextToken, 'GET', '/api/token/v1/token', headers: ['User-Agent' => 'sakala-cli/0.1.0 (linux; amd64)'])
        ->assertOk()
        ->assertExactJson(['data' => [
            'id' => $issued->token->id,
            'name' => 'cli',
            'scopes' => ['projects:read', 'deploy'],
            'inactive_scopes' => [],
            'workspace' => ['id' => $workspace->id, 'name' => 'Tim Kampus', 'slug' => 'tim-kampus', 'role' => 'owner'],
            'user' => ['id' => $owner->id, 'username' => 'budi', 'name' => 'Budi Santoso'],
            'expires_at' => now()->addDays(7)->toAtomString(),
            'created_at' => now()->toAtomString(),
        ]]);

    expect($response->getContent())->not->toContain($issued->plainTextToken)
        ->and($response->getContent())->not->toContain($issued->token->token);
});

test('DELETE /token revokes the token itself: 204, gone, recorded with reason self, and no api_token.used', function (): void {
    $user = User::factory()->create();
    $issued = issueApiToken($user, scopes: [ApiTokenScope::ProjectsRead]);

    tokenApiCall($this, $issued->plainTextToken, 'DELETE', '/api/token/v1/token')->assertNoContent();

    expect(PersonalAccessToken::query()->whereKey($issued->token->id)->exists())->toBeFalse()
        ->and(AuditEvent::query()->where('action', ApiTokenAudit::REVOKED)->value('metadata')['reason'])->toBe('self')
        ->and(AuditEvent::query()->where('action', ApiTokenAudit::USED)->count())->toBe(0);

    tokenApiCall($this, $issued->plainTextToken, 'GET', '/api/token/v1/token')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'TOKEN_INVALID');
});

// ─── Projects ────────────────────────────────────────────────────────────────

test('the project list pages up to 50, filters by slug, and is newest first', function (): void {
    $user = User::factory()->create();
    $workspace = teamWorkspace($user);
    $older = Project::factory()->inWorkspace($workspace, $user)->create(['slug' => 'toko-lama', 'created_at' => now()->subDay()]);
    $newer = Project::factory()->inWorkspace($workspace, $user)->create(['slug' => 'toko-baru']);
    $token = issueApiToken($user, $workspace, [ApiTokenScope::ProjectsRead])->plainTextToken;

    tokenApiCall($this, $token, 'GET', '/api/token/v1/projects')
        ->assertOk()
        ->assertJsonPath('data.0.id', $newer->id)
        ->assertJsonPath('data.1.id', $older->id)
        ->assertJsonPath('data.*.slug', ['toko-baru', 'toko-lama'])
        ->assertJsonPath('meta.per_page', 20)
        ->assertJsonPath('meta.total', 2);

    tokenApiCall($this, $token, 'GET', '/api/token/v1/projects?slug=toko-lama')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $older->id);

    tokenApiCall($this, $token, 'GET', '/api/token/v1/projects?slug=tidak-ada')->assertOk()->assertJsonCount(0, 'data');
    tokenApiCall($this, $token, 'GET', '/api/token/v1/projects?per_page=50')->assertOk()->assertJsonPath('meta.per_page', 50);
    tokenApiCall($this, $token, 'GET', '/api/token/v1/projects?per_page=51')->assertUnprocessable()->assertJsonValidationErrors('per_page');
});

test('a project ID that is not a UUID matches no route', function (): void {
    $user = User::factory()->create();
    $token = issueApiToken($user)->plainTextToken;

    tokenApiCall($this, $token, 'GET', '/api/token/v1/projects/toko-lama')->assertNotFound();
    tokenApiCall($this, $token, 'GET', '/api/token/v1/projects/'.fake()->uuid())->assertNotFound()->assertJsonPath('message', 'Data tidak ditemukan.')->assertJsonMissingPath('code');
});

// ─── Build log ───────────────────────────────────────────────────────────────

test('source=build reads the build log without the running app, and the default still sends both', function (): void {
    $user = User::factory()->create();
    $workspace = teamWorkspace($user);
    $project = Project::factory()->inWorkspace($workspace, $user)->create();
    $deployment = Deployment::factory()->create(['project_id' => $project->id]);
    foreach ([1 => ['npm run build', false], 2 => ['[runtime] listening on 3000', true]] as $sequence => [$message, $runtime]) {
        DeploymentLog::factory()->create(['deployment_id' => $deployment->id, 'sequence' => $sequence, 'message' => $message, 'runtime' => $runtime]);
    }
    $token = issueApiToken($user, $workspace, [ApiTokenScope::LogsRead])->plainTextToken;
    $uri = "/api/token/v1/projects/{$project->id}/deployments/{$deployment->id}/logs";

    tokenApiCall($this, $token, 'GET', "{$uri}?source=build")->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.message', 'npm run build');
    tokenApiCall($this, $token, 'GET', $uri)->assertOk()->assertJsonCount(2, 'data');
    tokenApiCall($this, $token, 'GET', "{$uri}?source=app")->assertUnprocessable()->assertJsonValidationErrors('source');
});

// ─── Rate limits ─────────────────────────────────────────────────────────────

test('each token has its own limit per minute, and 429 carries Retry-After and the X-RateLimit headers', function (): void {
    config()->set('sakala.rate_limits.token_api', 2);
    $user = User::factory()->create();
    $first = issueApiToken($user)->plainTextToken;
    $second = issueApiToken($user)->plainTextToken;

    tokenApiCall($this, $first, 'GET', '/api/token/v1/token')->assertOk()
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '1');
    tokenApiCall($this, $first, 'GET', '/api/token/v1/token')->assertOk()->assertHeader('X-RateLimit-Remaining', '0');

    $limited = tokenApiCall($this, $first, 'GET', '/api/token/v1/token')->assertTooManyRequests()
        ->assertHeader('Retry-After', '60')
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('X-RateLimit-Reset', (string) now()->addMinute()->getTimestamp());

    expect($limited->json('message'))->toBeString();

    // Another token of the same account is not affected.
    tokenApiCall($this, $second, 'GET', '/api/token/v1/token')->assertOk();

    $this->travel(61)->seconds();

    tokenApiCall($this, $first, 'GET', '/api/token/v1/token')->assertOk();
});

test('changes have a lower limit of their own, and reads still pass when it is spent', function (): void {
    config()->set('sakala.rate_limits.token_api', 50);
    config()->set('sakala.rate_limits.token_api_write', 1);
    $user = User::factory()->create();
    $subject = tokenApiProject($user, teamWorkspace($user));
    $token = issueApiToken($user, Project::query()->findOrFail($subject['project']->id)->workspace)->plainTextToken;
    $variables = tokenApiUri('projects/{project}/environment-variables', $subject);

    // The headers of a success name the route's own limit (docs/TOKEN_API.md, "Rate limit"): writes here.
    tokenApiCall($this, $token, 'POST', $variables, ['key' => 'ONE', 'value' => '1'])->assertCreated()
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0');
    tokenApiCall($this, $token, 'POST', $variables, ['key' => 'TWO', 'value' => '2'])
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', '1');

    tokenApiCall($this, $token, 'GET', $variables)->assertOk()->assertHeader('X-RateLimit-Limit', '50');
});

test('the headers of a runtime log search name the per-account log search limit', function (): void {
    config()->set('sakala.rate_limits.log_search', 7);
    $user = User::factory()->create();
    $workspace = teamWorkspace($user);
    $subject = tokenApiProject($user, $workspace);
    $token = issueApiToken($user, $workspace, [ApiTokenScope::LogsRead])->plainTextToken;

    tokenApiCall($this, $token, 'GET', tokenApiUri('projects/{project}/runtime-logs', $subject))->assertOk()
        ->assertHeader('X-RateLimit-Limit', '7')
        ->assertHeader('X-RateLimit-Remaining', '6');
});

// ─── Idempotency-Key ─────────────────────────────────────────────────────────

test('a deploy retried with the same Idempotency-Key returns the same deployment', function (): void {
    $user = User::factory()->create();
    $workspace = teamWorkspace($user);
    $subject = tokenApiProject($user, $workspace);
    $token = issueApiToken($user, $workspace, [ApiTokenScope::Deploy])->plainTextToken;
    $uri = tokenApiUri('projects/{project}/deployments', $subject);
    $key = ['Idempotency-Key' => '0193b2a4-1111-7000-8000-000000000001'];

    $first = tokenApiCall($this, $token, 'POST', $uri, ['branch' => 'main'], $key)->assertCreated();
    $again = tokenApiCall($this, $token, 'POST', $uri, ['branch' => 'main'], $key)->assertCreated();

    expect($again->json('data.id'))->toBe($first->json('data.id'))
        ->and(Deployment::query()->where('project_id', $subject['project']->id)->count())->toBe(2);
});

test('a deploy refuses an Idempotency-Key it cannot keep', function (string $key): void {
    $user = User::factory()->create();
    $workspace = teamWorkspace($user);
    $subject = tokenApiProject($user, $workspace);
    $token = issueApiToken($user, $workspace, [ApiTokenScope::Deploy])->plainTextToken;

    tokenApiCall($this, $token, 'POST', tokenApiUri('projects/{project}/deployments', $subject), ['branch' => 'main'], ['Idempotency-Key' => $key])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('Idempotency-Key');

    expect(Deployment::query()->where('project_id', $subject['project']->id)->count())->toBe(1);
})->with(['blank' => ['  '], 'over 191 characters' => [str_repeat('k', 192)]]);

test('a deploy through a token records the token on the deployment', function (): void {
    $user = User::factory()->create();
    $workspace = teamWorkspace($user);
    $subject = tokenApiProject($user, $workspace);
    $issued = issueApiToken($user, $workspace, [ApiTokenScope::Deploy]);

    $id = tokenApiCall($this, $issued->plainTextToken, 'POST', tokenApiUri('projects/{project}/deployments', $subject), ['branch' => 'main'])
        ->assertCreated()
        ->assertJsonPath('data.triggered_by.user_id', $user->id)
        ->json('data.id');

    expect(Deployment::query()->findOrFail($id)->requested_via_token_id)->toBe($issued->token->id);

    Deployment::query()->whereKey($id)->update(['status' => DeploymentStatus::Succeeded]);

    // A deploy from the Console records none.
    $console = $this->actingAs($user, 'web')->postJson("/api/v1/app/projects/{$subject['project']->id}/deployments", ['branch' => 'main'])->assertCreated();

    expect(Deployment::query()->findOrFail($console->json('data.id'))->requested_via_token_id)->toBeNull();
});

// ─── api_token.used ──────────────────────────────────────────────────────────

test('each successful change writes one api_token.used with the token, route, and subject, and never the IP or user agent', function (): void {
    $user = User::factory()->create();
    $workspace = teamWorkspace($user);
    $subject = tokenApiProject($user, $workspace);
    $issued = issueApiToken($user, $workspace);
    $token = $issued->plainTextToken;
    $headers = ['User-Agent' => 'sakala-cli/0.1.0 (linux; amd64)'];

    $deployment = tokenApiCall($this, $token, 'POST', tokenApiUri('projects/{project}/deployments', $subject), ['branch' => 'main'], $headers)->assertCreated()->json('data.id');
    tokenApiCall($this, $token, 'POST', tokenApiUri('projects/{project}/environment-variables', $subject), ['key' => 'FROM_CLI', 'value' => 'x'], $headers)->assertCreated();
    tokenApiCall($this, $token, 'PATCH', tokenApiUri('projects/{project}/environment-variables/{variable}', $subject), ['value' => 'y'], $headers)->assertOk();
    tokenApiCall($this, $token, 'DELETE', tokenApiUri('projects/{project}/environment-variables/{variable}', $subject), headers: $headers)->assertNoContent();
    tokenApiCall($this, $token, 'POST', '/api/token/v1/projects/'.$subject['project']->id.'/deployments/'.$deployment.'/cancel', headers: $headers)->assertSuccessful();

    // Reads and refusals write nothing.
    tokenApiCall($this, $token, 'GET', tokenApiUri('projects/{project}', $subject), headers: $headers)->assertOk();
    tokenApiCall($this, $token, 'POST', tokenApiUri('projects/{project}/environment-variables', $subject), ['key' => 'bad key'], $headers)->assertUnprocessable();

    $events = AuditEvent::query()->where('action', ApiTokenAudit::USED)->orderBy('id')->get();

    expect($events)->toHaveCount(5)
        ->and($events->pluck('ip_address')->unique()->all())->toBe([null])
        ->and($events->pluck('user_agent')->unique()->all())->toBe([null])
        ->and($events->pluck('actor_id')->unique()->all())->toBe([(string) $user->id])
        ->and($events->pluck('subject_type')->unique()->all())->toBe([PersonalAccessToken::class])
        ->and($events->pluck('subject_id')->unique()->all())->toBe([(string) $issued->token->id]);

    $base = ['token_id' => $issued->token->id, 'workspace_id' => $workspace->id, 'project_id' => $subject['project']->id];

    expect($events->pluck('metadata')->all())->toEqual([
        [...$base, 'route' => 'api.token.v1.projects.deployments.store', 'deployment_id' => $deployment, 'variable_key' => null],
        [...$base, 'route' => 'api.token.v1.projects.environment-variables.store', 'deployment_id' => null, 'variable_key' => 'FROM_CLI'],
        [...$base, 'route' => 'api.token.v1.projects.environment-variables.update', 'deployment_id' => null, 'variable_key' => 'APP_NAME'],
        [...$base, 'route' => 'api.token.v1.projects.environment-variables.destroy', 'deployment_id' => null, 'variable_key' => 'APP_NAME'],
        [...$base, 'route' => 'api.token.v1.projects.deployments.cancel', 'deployment_id' => $deployment, 'variable_key' => null],
    ]);

    expect(json_encode($events->pluck('metadata')->all()))->not->toContain('sakala-cli')->not->toContain('127.0.0.1');
});

test('a rollback through a token records the new deployment and keeps its Idempotency-Key', function (): void {
    ['team' => $team, 'project' => $project, 'live' => $live, 'old' => $previous] = rollbackTwoVersions();
    $issued = issueApiToken($team['owner'], $team['workspace'], [ApiTokenScope::Deploy]);
    $uri = "/api/token/v1/projects/{$project->id}/deployments/{$previous->id}/rollback";
    $key = ['Idempotency-Key' => '0193b2a4-2222-7000-8000-000000000002'];

    $first = tokenApiCall($this, $issued->plainTextToken, 'POST', $uri, headers: $key)->assertCreated();
    $again = tokenApiCall($this, $issued->plainTextToken, 'POST', $uri, headers: $key)->assertCreated();

    expect($again->json('data.id'))->toBe($first->json('data.id'))
        ->and($live->id)->not->toBe($first->json('data.id'))
        ->and(AuditEvent::query()->where('action', RecordRollbackAction::AUDIT_ACTION)->count())->toBe(1)
        ->and(AuditEvent::query()->whereNotNull('ip_address')->orWhereNotNull('user_agent')->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', ApiTokenAudit::USED)->get()->pluck('metadata.deployment_id')->unique()->all())->toBe([$first->json('data.id')]);
});

test('a viewer\'s token reads the variables but never a secret value', function (): void {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $workspace = teamWorkspace($owner, [[$viewer, WorkspaceRole::Viewer]]);
    $subject = tokenApiProject($owner, $workspace);
    $token = issueApiToken($viewer, $workspace, [ApiTokenScope::VariablesRead])->plainTextToken;

    tokenApiCall($this, $token, 'GET', tokenApiUri('projects/{project}/environment-variables', $subject))
        ->assertOk()
        ->assertJsonPath('data.0.key', 'APP_NAME')
        ->assertJsonPath('data.0.is_secret', false);
});
