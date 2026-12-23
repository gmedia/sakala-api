<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\AuditEvent;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Notifications\Account\ApiTokenCreatedNotification;
use App\Services\ApiToken\ApiTokenPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Console management of personal access tokens (api #130, PR B):
 * /api/v1/app/api-tokens, session only, behind SAKALA_API_TOKENS_ENABLED.
 */

uses(LazilyRefreshDatabase::class);

const API_TOKENS_URL = '/api/v1/app/api-tokens';

beforeEach(function (): void {
    enableApiTokens();
    Notification::fake();
});

/** A route like the token API's (PR C): proves whether a plaintext authenticates. */
function apiTokenProbe(): string
{
    app('router')->middleware(['api', 'auth:sanctum'])->get('api/api-token-probe', static fn (Request $request): array => [
        'id' => $request->user()?->id,
    ]);

    return '/api/api-token-probe';
}

/** @param array<string, mixed> $overrides */
function createApiTokenAs(object $test, User $user, array $overrides = []): TestResponse
{
    return $test->actingAs($user, 'web')->postJson(API_TOKENS_URL, [
        'name' => 'laptop-kampus',
        'workspace_id' => $user->personalWorkspace()->value('id'),
        'scopes' => ['projects:read', 'logs:read'],
        ...$overrides,
    ]);
}

function apiTokenRequestFresh(object $test): object
{
    auth()->forgetGuards();
    $test->flushHeaders();

    return $test;
}

// ─── Flag ────────────────────────────────────────────────────────────────────

test('every endpoint answers 404 while the flag is off', function (): void {
    config()->set('sakala.api_tokens.enabled', false);
    $user = User::factory()->create();
    $token = issueApiToken($user)->token;

    $this->actingAs($user, 'web');
    $this->getJson(API_TOKENS_URL)->assertNotFound();
    $this->postJson(API_TOKENS_URL, ['name' => 'x'])->assertNotFound();
    $this->deleteJson(API_TOKENS_URL)->assertNotFound();
    $this->postJson(API_TOKENS_URL."/{$token->id}/regenerate")->assertNotFound();
    $this->deleteJson(API_TOKENS_URL."/{$token->id}")->assertNotFound();

    expect(PersonalAccessToken::query()->count())->toBe(1);
});

test('a guest gets 401', function (): void {
    $this->getJson(API_TOKENS_URL)->assertUnauthorized();
    $this->postJson(API_TOKENS_URL, [])->assertUnauthorized();
});

// ─── Create ──────────────────────────────────────────────────────────────────

test('creating returns the plaintext once, stores only its hash, audits without it, and tells the owner', function (): void {
    $user = User::factory()->create();
    $workspaceId = $user->personalWorkspace()->value('id');

    $response = createApiTokenAs($this, $user)
        ->assertCreated()
        ->assertJsonPath('data.token.name', 'laptop-kampus')
        ->assertJsonPath('data.token.workspace.id', $workspaceId)
        ->assertJsonPath('data.token.workspace.role', 'owner')
        ->assertJsonPath('data.token.scopes', ['projects:read', 'logs:read'])
        ->assertJsonPath('data.token.inactive_scopes', [])
        ->assertJsonPath('data.token.expired', false)
        ->assertJsonPath('data.token.last_used_at', null)
        ->assertJsonMissingPath('data.token.token');

    $plain = $response->json('data.plain_text_token');
    $token = PersonalAccessToken::query()->sole();

    expect($plain)->toMatch(ApiTokenPolicy::PLAINTEXT_PATTERN)
        ->and(str_contains($plain, '|'))->toBeFalse()
        ->and($token->token)->toBe(hash('sha256', $plain))
        ->and($token->workspace_id)->toBe($workspaceId)
        ->and($token->abilities)->toBe(['projects:read', 'logs:read'])
        ->and($token->expires_at?->diffInDays(now(), absolute: true))->toEqualWithDelta(30, 0.01)
        ->and($response->json('data.token.id'))->toBe($token->id);

    $audit = AuditEvent::query()->where('action', 'api_token.created')->sole();

    expect($audit->actor_id)->toBe((string) $user->id)
        ->and($audit->subject_id)->toBe((string) $token->id)
        ->and($audit->ip_address)->toBeNull()
        ->and($audit->user_agent)->toBeNull()
        ->and($audit->metadata)->toMatchArray([
            'user_id' => $user->id,
            'name' => 'laptop-kampus',
            'scopes' => ['projects:read', 'logs:read'],
            'workspace_id' => $workspaceId,
            'reason' => 'user',
        ])
        ->and(json_encode($audit->metadata))->not->toContain($plain)
        ->and(json_encode($audit->metadata))->not->toContain($token->token);

    Notification::assertSentTo($user, ApiTokenCreatedNotification::class, function (ApiTokenCreatedNotification $notification, array $channels) use ($user, $plain): bool {
        $stored = $notification->toArray($user);

        return $channels === ['database', 'broadcast', 'mail']
            && $stored['category'] === 'account_security'
            && str_starts_with($stored['message'], 'Token API baru dibuat: laptop-kampus untuk workspace ')
            && ! str_contains($stored['message'], $plain)
            && ! str_contains((string) $notification->toMail($user)->render(), $plain);
    });

    // The plaintext authenticates; the hash does not.
    apiTokenRequestFresh($this)->withToken($plain)->getJson(apiTokenProbe())->assertOk()->assertJsonPath('id', $user->id);
    apiTokenRequestFresh($this)->withToken($token->token)->getJson(apiTokenProbe())->assertUnauthorized();
});

test('the notice goes in-app only while email delivery is off or the address is unverified', function (): void {
    $user = User::factory()->create();
    config()->set('sakala.email_delivery_enabled', false);

    createApiTokenAs($this, $user)->assertCreated();

    Notification::assertSentTo($user, ApiTokenCreatedNotification::class, fn ($n, array $channels): bool => $channels === ['database', 'broadcast']);

    $notification = new ApiTokenCreatedNotification('cli', 'Pribadi', now());
    config()->set('sakala.email_delivery_enabled', true);

    expect($notification->via(User::factory()->unverified()->create()))->toBe(['database', 'broadcast']);
});

test('the lifetime is 7, 30, or 90 days, capped by SAKALA_API_TOKEN_MAX_DAYS', function (): void {
    $user = User::factory()->create();

    createApiTokenAs($this, $user, ['expires_in_days' => 90])->assertCreated();
    expect(PersonalAccessToken::query()->sole()->expires_at?->diffInDays(now(), absolute: true))->toEqualWithDelta(90, 0.01);

    createApiTokenAs($this, $user, ['expires_in_days' => 60])->assertUnprocessable()->assertJsonValidationErrors('expires_in_days');
    createApiTokenAs($this, $user, ['expires_in_days' => 0])->assertUnprocessable()->assertJsonValidationErrors('expires_in_days');

    config()->set('sakala.api_tokens.max_days', 30);

    createApiTokenAs($this, $user, ['expires_in_days' => 90])->assertUnprocessable()->assertJsonValidationErrors('expires_in_days');
    createApiTokenAs($this, $user, ['expires_in_days' => 7])->assertCreated();

    // Below the shortest option the shortest still works, and is the default.
    config()->set('sakala.api_tokens.max_days', 1);
    expect(app(ApiTokenPolicy::class)->expiryDaysOptions())->toBe([7])
        ->and(app(ApiTokenPolicy::class)->defaultExpiryDays())->toBe(7);
});

test('the request is validated', function (array $overrides, string $field): void {
    createApiTokenAs($this, User::factory()->create(), $overrides)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'no name' => [['name' => '   '], 'name'],
    'long name' => [['name' => str_repeat('a', 101)], 'name'],
    'control character' => [['name' => "laptop\nkampus"], 'name'],
    'no workspace' => [['workspace_id' => null], 'workspace_id'],
    'workspace not a uuid' => [['workspace_id' => 'pribadi'], 'workspace_id'],
    'no scopes' => [['scopes' => []], 'scopes'],
    'unknown scope' => [['scopes' => ['projects:read', 'admin']], 'scopes.1'],
    'secret reading is no scope' => [['scopes' => ['variables:reveal']], 'scopes.0'],
    'duplicate scope' => [['scopes' => ['deploy', 'deploy']], 'scopes.0'],
]);

test('a workspace the user is not a member of, or one that does not exist, is refused on workspace_id', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    createApiTokenAs($this, $user, ['workspace_id' => $other->personalWorkspace()->value('id')])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('workspace_id');
    createApiTokenAs($this, $user, ['workspace_id' => (string) Str::uuid7()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('workspace_id');

    expect(PersonalAccessToken::query()->count())->toBe(0);
});

// ─── Role matrix ─────────────────────────────────────────────────────────────

test('a scope above the role in the workspace answers API_TOKEN_SCOPE_NOT_ALLOWED', function (WorkspaceRole $role, array $allowed, array $refused): void {
    $owner = User::factory()->create();
    $user = User::factory()->create();
    $team = teamWorkspace($owner, $role === WorkspaceRole::Owner ? [] : [[$user, $role]]);

    if ($role === WorkspaceRole::Owner) {
        addWorkspaceMember($team, $user, WorkspaceRole::Owner);
    }

    foreach ($allowed as $scope) {
        createApiTokenAs($this, $user, ['workspace_id' => $team->id, 'scopes' => [$scope]])->assertCreated();
    }

    foreach ($refused as $scope) {
        createApiTokenAs($this, $user, ['workspace_id' => $team->id, 'scopes' => ['projects:read', $scope]])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => "Peranmu di workspace ini {$role->label()}, jadi izin ini tidak tersedia: {$scope}.",
                'code' => 'API_TOKEN_SCOPE_NOT_ALLOWED',
                'scopes' => [$scope],
                'role' => $role->value,
            ]);
    }

    expect(PersonalAccessToken::query()->count())->toBe(count($allowed));
})->with([
    'owner' => [WorkspaceRole::Owner, ['projects:read', 'logs:read', 'deploy', 'variables:read', 'variables:write'], []],
    'member' => [WorkspaceRole::Member, ['projects:read', 'logs:read', 'deploy', 'variables:read', 'variables:write'], []],
    'viewer' => [WorkspaceRole::Viewer, ['projects:read', 'logs:read', 'variables:read'], ['deploy', 'variables:write']],
]);

test('after a demotion the list marks the scopes that no longer apply, and none once the membership is gone', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = teamWorkspace($owner, [[$member, WorkspaceRole::Member]]);

    createApiTokenAs($this, $member, ['workspace_id' => $team->id, 'scopes' => ['projects:read', 'deploy', 'variables:write']])->assertCreated();

    WorkspaceMember::query()->where('workspace_id', $team->id)->where('user_id', $member->id)->update(['role' => WorkspaceRole::Viewer]);

    $this->actingAs($member, 'web')->getJson(API_TOKENS_URL)
        ->assertOk()
        ->assertJsonPath('data.0.workspace.role', 'viewer')
        ->assertJsonPath('data.0.scopes', ['projects:read', 'deploy', 'variables:write'])
        ->assertJsonPath('data.0.inactive_scopes', ['deploy', 'variables:write']);

    WorkspaceMember::query()->where('workspace_id', $team->id)->where('user_id', $member->id)->delete();

    $this->actingAs($member, 'web')->getJson(API_TOKENS_URL)
        ->assertOk()
        ->assertJsonPath('data.0.workspace.role', null)
        ->assertJsonPath('data.0.inactive_scopes', ['projects:read', 'deploy', 'variables:write']);
});

// ─── Limits ──────────────────────────────────────────────────────────────────

test('the 11th unexpired token answers API_TOKEN_LIMIT_EXCEEDED; expired ones do not count', function (): void {
    config()->set('sakala.rate_limits.api_token_create', 100);
    $user = User::factory()->create();
    issueApiToken($user, expiresAt: now()->subDay());

    foreach (range(1, 10) as $ignored) {
        createApiTokenAs($this, $user)->assertCreated();
    }

    createApiTokenAs($this, $user)
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'Kamu sudah punya 10 token aktif. Cabut yang tidak dipakai dulu.',
            'code' => 'API_TOKEN_LIMIT_EXCEEDED',
            'limit' => 10,
            'current' => 10,
        ]);

    expect(PersonalAccessToken::query()->count())->toBe(11);

    $this->actingAs($user, 'web')->getJson(API_TOKENS_URL)
        ->assertOk()
        ->assertJsonCount(11, 'data')
        ->assertJsonPath('meta.limit', 10)
        ->assertJsonPath('meta.unexpired_count', 10);

    // Another account has its own limit.
    createApiTokenAs($this, User::factory()->create())->assertCreated();
});

test('SAKALA_API_TOKENS_MAX_PER_USER sets the limit', function (): void {
    config()->set('sakala.api_tokens.max_per_user', 2);
    $user = User::factory()->create();

    createApiTokenAs($this, $user)->assertCreated();
    createApiTokenAs($this, $user)->assertCreated();
    createApiTokenAs($this, $user)->assertUnprocessable()->assertJsonPath('code', 'API_TOKEN_LIMIT_EXCEEDED')->assertJsonPath('limit', 2);
});

test('creating and regenerating share a limit of 10 per hour per account', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 9) as $ignored) {
        createApiTokenAs($this, $user)->assertCreated();
    }

    $token = PersonalAccessToken::query()->firstOrFail();
    $this->actingAs($user, 'web')->postJson(API_TOKENS_URL."/{$token->id}/regenerate")->assertOk();

    createApiTokenAs($this, $user)->assertTooManyRequests()->assertHeader('Retry-After');
    $this->actingAs($user, 'web')->postJson(API_TOKENS_URL."/{$token->id}/regenerate")->assertTooManyRequests();

    // Another account is not affected.
    createApiTokenAs($this, User::factory()->create())->assertCreated();

    // An hour later it opens again; the account holds 9 tokens, so a 10th fits.
    $this->travel(61)->minutes();

    createApiTokenAs($this, $user)->assertCreated();
});

test('creating locks the user row before counting', function (): void {
    $user = User::factory()->create();
    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    createApiTokenAs($this, $user)->assertCreated();

    $userLock = collect($queries)->search(static fn (string $sql): bool => str_contains($sql, 'from "users"') && str_contains($sql, 'where "users"."id" = ?') && str_contains($sql, 'limit 1'));
    $count = collect($queries)->search(static fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, 'personal_access_tokens'));
    $insert = collect($queries)->search(static fn (string $sql): bool => str_starts_with($sql, 'insert into "personal_access_tokens"'));

    // SQLite compiles no FOR UPDATE; the PostgreSQL suite proves the lock
    // (tests/Feature/Concurrency/ApiTokenLimitLockingTest.php).
    expect($userLock)->not->toBeFalse()
        ->and($count)->toBeGreaterThan($userLock)
        ->and($insert)->toBeGreaterThan($count);
});

// ─── List ────────────────────────────────────────────────────────────────────

test('the list shows only the account\'s own tokens, newest first, expired ones flagged, never a hash', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    issueApiToken($other);
    $this->travel(-2)->days();
    $old = issueApiToken($user, expiresAt: now()->addDay())->token;
    $this->travelBack();
    $new = issueApiToken($user)->token;
    $old->forceFill(['last_used_at' => now()->subHour(), 'last_used_ip' => '203.0.113.7', 'last_used_user_agent' => 'sakala-cli/0.1.0'])->save();

    $response = $this->actingAs($user, 'web')->getJson(API_TOKENS_URL)
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $new->id)
        ->assertJsonPath('data.0.expired', false)
        ->assertJsonPath('data.1.id', $old->id)
        ->assertJsonPath('data.1.expired', true)
        ->assertJsonPath('data.1.last_used_ip', '203.0.113.7')
        ->assertJsonPath('data.1.last_used_user_agent', 'sakala-cli/0.1.0')
        ->assertJsonPath('meta.unexpired_count', 1);

    expect(array_keys($response->json('data.0')))->toBe([
        'id', 'name', 'workspace', 'scopes', 'inactive_scopes', 'awaiting_two_factor', 'expires_at', 'expired',
        'last_used_at', 'last_used_ip', 'last_used_user_agent', 'created_at',
    ])
        ->and($response->getContent())->not->toContain($new->token)
        ->and($response->getContent())->not->toContain($old->token);
});

// ─── Regenerate ──────────────────────────────────────────────────────────────

test('regenerating replaces the plaintext on the same row and restarts the expiry with the same lifetime', function (): void {
    $user = User::factory()->create();
    $plain = createApiTokenAs($this, $user, ['expires_in_days' => 90, 'scopes' => ['deploy']])->json('data.plain_text_token');
    $token = PersonalAccessToken::query()->sole();
    $token->forceFill(['last_used_at' => now(), 'last_used_ip' => '203.0.113.7', 'last_used_user_agent' => 'ci'])->save();

    $this->travel(10)->days();

    $response = $this->actingAs($user, 'web')->postJson(API_TOKENS_URL."/{$token->id}/regenerate")
        ->assertOk()
        ->assertJsonPath('data.token.id', $token->id)
        ->assertJsonPath('data.token.name', 'laptop-kampus')
        ->assertJsonPath('data.token.scopes', ['deploy'])
        ->assertJsonPath('data.token.last_used_at', null)
        ->assertJsonPath('data.token.last_used_ip', null);

    $newPlain = $response->json('data.plain_text_token');
    $fresh = $token->fresh();

    expect($newPlain)->toMatch(ApiTokenPolicy::PLAINTEXT_PATTERN)
        ->and($newPlain)->not->toBe($plain)
        ->and($fresh->token)->toBe(hash('sha256', $newPlain))
        ->and($fresh->created_at?->diffInSeconds(now(), absolute: true))->toBeLessThan(5)
        ->and($fresh->expires_at?->diffInDays(now(), absolute: true))->toEqualWithDelta(90, 0.01)
        ->and(PersonalAccessToken::query()->count())->toBe(1);

    apiTokenRequestFresh($this)->withToken($plain)->getJson(apiTokenProbe())->assertUnauthorized();
    apiTokenRequestFresh($this)->withToken($newPlain)->getJson(apiTokenProbe())->assertOk();

    expect(AuditEvent::query()->where('action', 'api_token.regenerated')->sole()->metadata)
        ->toMatchArray(['reason' => 'user', 'scopes' => ['deploy']]);

    // A chosen lifetime instead.
    $this->actingAs($user, 'web')->postJson(API_TOKENS_URL."/{$token->id}/regenerate", ['expires_in_days' => 7])->assertOk();
    expect($token->fresh()->expires_at?->diffInDays(now(), absolute: true))->toEqualWithDelta(7, 0.01);

    // Only a new token is announced.
    Notification::assertSentToTimes($user, ApiTokenCreatedNotification::class, 1);
});

test('another account\'s token, or one of a workspace the user left, answers 404 on regenerate and revoke', function (): void {
    $user = User::factory()->create();
    $foreign = issueApiToken(User::factory()->create())->token;

    $this->actingAs($user, 'web')->postJson(API_TOKENS_URL."/{$foreign->id}/regenerate")->assertNotFound();
    $this->actingAs($user, 'web')->deleteJson(API_TOKENS_URL."/{$foreign->id}")->assertNotFound();
    $this->actingAs($user, 'web')->postJson(API_TOKENS_URL.'/999999/regenerate')->assertNotFound();

    $owner = User::factory()->create();
    $team = teamWorkspace($owner, [[$user, WorkspaceRole::Member]]);
    $stale = issueApiToken($user, $team)->token;
    WorkspaceMember::query()->where('workspace_id', $team->id)->where('user_id', $user->id)->delete();

    $this->actingAs($user, 'web')->postJson(API_TOKENS_URL."/{$stale->id}/regenerate")->assertNotFound();

    expect($foreign->fresh()?->token)->toBe($foreign->token)
        ->and($stale->fresh()?->token)->toBe($stale->token);
});

test('regenerating an expired token counts it toward the limit again', function (): void {
    config()->set('sakala.api_tokens.max_per_user', 1);
    $user = User::factory()->create();
    $expired = issueApiToken($user, expiresAt: now()->subDay())->token;
    $active = issueApiToken($user)->token;

    $this->actingAs($user, 'web')->postJson(API_TOKENS_URL."/{$expired->id}/regenerate")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'API_TOKEN_LIMIT_EXCEEDED');

    // An unexpired one takes no new place.
    $this->actingAs($user, 'web')->postJson(API_TOKENS_URL."/{$active->id}/regenerate")->assertOk();
});

// ─── Revoke ──────────────────────────────────────────────────────────────────

test('revoking deletes the token, audits it, and it stops authenticating', function (): void {
    $user = User::factory()->create();
    $issued = issueApiToken($user);
    $kept = issueApiToken($user);

    $this->actingAs($user, 'web')->deleteJson(API_TOKENS_URL."/{$issued->token->id}")->assertNoContent();

    expect(PersonalAccessToken::query()->pluck('id')->all())->toBe([$kept->token->id])
        ->and(AuditEvent::query()->where('action', 'api_token.revoked')->sole()->metadata)
        ->toMatchArray(['reason' => 'user', 'user_id' => $user->id]);

    apiTokenRequestFresh($this)->withToken($issued->plainTextToken)->getJson(apiTokenProbe())->assertUnauthorized();
});

test('revoking all deletes every token of the account, in every workspace, with one audit event', function (): void {
    $user = User::factory()->create();
    $team = teamWorkspace(User::factory()->create(), [[$user, WorkspaceRole::Member]]);
    issueApiToken($user);
    issueApiToken($user, $team);
    issueApiToken($user, expiresAt: now()->subDay());
    $other = issueApiToken(User::factory()->create())->token;

    $this->actingAs($user, 'web')->deleteJson(API_TOKENS_URL)->assertNoContent();

    expect(PersonalAccessToken::query()->pluck('id')->all())->toBe([$other->id]);

    $audit = AuditEvent::query()->where('action', 'api_token.revoked_all')->sole();

    expect($audit->subject_id)->toBe((string) $user->id)
        ->and($audit->metadata)->toBe(['count' => 3, 'reason' => 'user'])
        ->and($audit->ip_address)->toBeNull();

    // Nothing left: no event.
    $this->actingAs($user, 'web')->deleteJson(API_TOKENS_URL)->assertNoContent();
    expect(AuditEvent::query()->where('action', 'api_token.revoked_all')->count())->toBe(1);
});

// ─── A token cannot manage tokens ────────────────────────────────────────────

test('every management endpoint refuses a valid bearer token, also one with every scope', function (): void {
    $user = User::factory()->create();
    $issued = issueApiToken($user);
    $probe = apiTokenProbe();

    apiTokenRequestFresh($this)->withToken($issued->plainTextToken)->getJson($probe)->assertOk();

    $calls = [
        ['GET', API_TOKENS_URL, []],
        ['POST', API_TOKENS_URL, ['name' => 'x', 'workspace_id' => $user->personalWorkspace()->value('id'), 'scopes' => ['deploy']]],
        ['POST', API_TOKENS_URL."/{$issued->token->id}/regenerate", []],
        ['DELETE', API_TOKENS_URL."/{$issued->token->id}", []],
        ['DELETE', API_TOKENS_URL, []],
    ];

    foreach ($calls as [$method, $uri, $body]) {
        apiTokenRequestFresh($this)->withToken($issued->plainTextToken)->json($method, $uri, $body)->assertUnauthorized();
    }

    expect(PersonalAccessToken::query()->sole()->token)->toBe($issued->token->token);
});

// ─── Contract ────────────────────────────────────────────────────────────────

test('the OpenAPI document builds and describes the endpoints, the codes, and no hash', function (): void {
    config()->set('scramble.enabled', true);
    $document = $this->getJson('/docs/api.json')->assertOk()->json();
    $encoded = json_encode($document);

    expect($document['paths'])->toHaveKeys(['/v1/app/api-tokens', '/v1/app/api-tokens/{apiToken}', '/v1/app/api-tokens/{apiToken}/regenerate'])
        ->and($document['components']['schemas']['ApiTokenResource']['properties'])->not->toHaveKey('token')
        ->and(array_keys($document['components']['schemas']['ApiTokenResource']['properties']))->toContain('inactive_scopes', 'last_used_ip')
        ->and($document['components']['schemas']['NewApiTokenResource']['properties'])->toHaveKeys(['plain_text_token', 'token'])
        ->and($encoded)->toContain('API_TOKEN_LIMIT_EXCEEDED')
        ->and($encoded)->toContain('API_TOKEN_SCOPE_NOT_ALLOWED');
});

test('pilot-limits tells the Console whether tokens are on, and the rules it shows', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user, 'web')->getJson('/api/v1/app/pilot-limits')
        ->assertOk()
        ->assertJsonPath('data.api_tokens.enabled', true)
        ->assertJsonPath('data.api_tokens.max_per_user', 10)
        ->assertJsonPath('data.api_tokens.expiry_days', [7, 30, 90])
        ->assertJsonPath('data.api_tokens.default_expiry_days', 30)
        ->assertJsonPath('data.api_tokens.scopes', [
            ['scope' => 'projects:read', 'minimum_role' => 'viewer'],
            ['scope' => 'logs:read', 'minimum_role' => 'viewer'],
            ['scope' => 'deploy', 'minimum_role' => 'member'],
            ['scope' => 'variables:read', 'minimum_role' => 'viewer'],
            ['scope' => 'variables:write', 'minimum_role' => 'member'],
        ])
        ->assertJsonPath('data.api_tokens.presets.read_only', ['projects:read', 'logs:read'])
        ->assertJsonPath('data.api_tokens.presets.ci_deploy', ['projects:read', 'logs:read', 'deploy']);

    config()->set('sakala.api_tokens.enabled', false);

    $this->actingAs($user, 'web')->getJson('/api/v1/app/pilot-limits')->assertOk()->assertJsonPath('data.api_tokens.enabled', false);
});
