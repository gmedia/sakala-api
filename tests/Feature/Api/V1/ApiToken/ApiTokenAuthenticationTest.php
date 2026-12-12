<?php

declare(strict_types=1);

use App\Enums\ApiTokenScope;
use App\Enums\UserRole;
use App\Enums\WorkspaceRole;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Services\ApiToken\ApiTokenPolicy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Laravel\Sanctum\TransientToken;

/*
 * What a bearer token is accepted for (api #130, PR B): the fail-closed check
 * in Sanctum::authenticateAccessTokensUsing, the throttled last-used write,
 * and the workspace binding in ProjectPolicy. The token surface itself is
 * PR C; a probe route stands in for it.
 */

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    enableApiTokens();

    app('router')->middleware(['api', 'auth:sanctum'])->get('api/token-auth-probe', static fn (Request $request): array => [
        'id' => $request->user()?->id,
        'token_id' => $request->user()?->currentAccessToken()?->getKey(),
    ]);
});

function tokenProbe(object $test, string $plainText, array $headers = []): TestResponse
{
    auth()->forgetGuards();
    $test->flushHeaders();

    return $test->withHeaders($headers)->withToken($plainText)->getJson('/api/token-auth-probe');
}

test('Sanctum uses the app model and a token bound to a workspace authenticates', function (): void {
    $user = User::factory()->create();
    $issued = issueApiToken($user);

    expect(Sanctum::$personalAccessTokenModel)->toBe(PersonalAccessToken::class);

    tokenProbe($this, $issued->plainTextToken)->assertOk()->assertExactJson(['id' => $user->id, 'token_id' => $issued->token->id]);
});

test('a token is refused while the flag is off, including one issued while it was on', function (): void {
    $issued = issueApiToken(User::factory()->create());
    config()->set('sakala.api_tokens.enabled', false);

    tokenProbe($this, $issued->plainTextToken)->assertUnauthorized();

    config()->set('sakala.api_tokens.enabled', true);

    tokenProbe($this, $issued->plainTextToken)->assertOk();
});

test('a legacy token without a workspace, an expired one, and one without an expiry are refused', function (): void {
    $user = User::factory()->create();

    tokenProbe($this, issueApiToken($user, workspace: false)->plainTextToken)->assertUnauthorized();
    tokenProbe($this, issueApiToken($user, expiresAt: now()->subSecond())->plainTextToken)->assertUnauthorized();
    tokenProbe($this, issueApiToken($user, expiresAt: false)->plainTextToken)->assertUnauthorized();

    // One made the old way, by Sanctum's createToken, has neither.
    tokenProbe($this, $user->createToken('legacy')->plainTextToken)->assertUnauthorized();
});

test('a token expires at its expires_at', function (): void {
    $issued = issueApiToken(User::factory()->create(), expiresAt: now()->addHour());

    tokenProbe($this, $issued->plainTextToken)->assertOk();

    $this->travel(61)->minutes();

    tokenProbe($this, $issued->plainTextToken)->assertUnauthorized();
});

test('a token is refused once its user is no longer a member of its workspace, even if the row was left behind', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = teamWorkspace($owner, [[$member, WorkspaceRole::Member]]);
    $issued = issueApiToken($member, $team);

    tokenProbe($this, $issued->plainTextToken)->assertOk();

    WorkspaceMember::query()->where('workspace_id', $team->id)->where('user_id', $member->id)->delete();

    tokenProbe($this, $issued->plainTextToken)->assertUnauthorized();
});

test('the Console session never stands in for a token, and Sanctum\'s id| form of a token is the same token', function (): void {
    $user = User::factory()->create();
    $issued = issueApiToken($user);

    $this->actingAs($user, 'web')->getJson('/api/token-auth-probe')->assertUnauthorized();

    tokenProbe($this, $issued->token->id.'|'.$issued->plainTextToken)->assertOk();
    tokenProbe($this, ($issued->token->id + 1).'|'.$issued->plainTextToken)->assertUnauthorized();
});

// ─── Last used ───────────────────────────────────────────────────────────────

/** @return Closure(): int how many writes to personal_access_tokens ran since */
function countTokenWrites(): Closure
{
    $writes = 0;
    DB::listen(static function (QueryExecuted $query) use (&$writes): void {
        if (str_starts_with($query->sql, 'update "personal_access_tokens"')) {
            $writes++;
        }
    });

    return static function () use (&$writes): int {
        return $writes;
    };
}

test('the last use is written at most once a minute, or at once when the address or user agent changes', function (): void {
    $issued = issueApiToken(User::factory()->create());
    $writes = countTokenWrites();
    $cli = ['User-Agent' => 'sakala-cli/0.1.0 (linux; amd64)'];
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);

    tokenProbe($this, $issued->plainTextToken, $cli)->assertOk();

    $token = $issued->token->fresh();
    $firstUse = $token->last_used_at;

    expect($writes())->toBe(1)
        ->and($token->last_used_user_agent)->toBe('sakala-cli/0.1.0 (linux; amd64)')
        ->and($token->last_used_ip)->toBe('203.0.113.7')
        ->and($firstUse)->not->toBeNull();

    // A CLI following logs: many requests within the minute, one write.
    foreach (range(1, 5) as $ignored) {
        $this->travel(5)->seconds();
        tokenProbe($this, $issued->plainTextToken, $cli)->assertOk();
    }

    expect($writes())->toBe(1)
        ->and($issued->token->fresh()->last_used_at?->equalTo($firstUse))->toBeTrue();

    // Another user agent is written at once.
    tokenProbe($this, $issued->plainTextToken, ['User-Agent' => 'curl/8.0'] + $cli)->assertOk();

    expect($writes())->toBe(2)
        ->and($issued->token->fresh()->last_used_user_agent)->toBe('curl/8.0');

    // After a minute the same client is written again.
    $this->travel(61)->seconds();
    tokenProbe($this, $issued->plainTextToken, ['User-Agent' => 'curl/8.0'] + $cli)->assertOk();

    expect($writes())->toBe(3);

    // Another address is written at once too.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8']);
    tokenProbe($this, $issued->plainTextToken, ['User-Agent' => 'curl/8.0'])->assertOk();

    expect($writes())->toBe(4)
        ->and($issued->token->fresh()->last_used_ip)->toBe('203.0.113.8');

    // A refused token writes nothing.
    tokenProbe($this, 'skl_pat_'.str_repeat('a', 48))->assertUnauthorized();

    expect($writes())->toBe(4);
});

test('the user agent is cut to 255 characters and the address is the client\'s', function (): void {
    $issued = issueApiToken(User::factory()->create());

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.23']);
    tokenProbe($this, $issued->plainTextToken, ['User-Agent' => str_repeat('x', 300)])->assertOk();

    $token = $issued->token->fresh();

    expect(mb_strlen((string) $token->last_used_user_agent))->toBe(ApiTokenPolicy::USER_AGENT_MAX_LENGTH)
        ->and($token->last_used_ip)->toBe('198.51.100.23')
        // Not a change of the token itself.
        ->and($token->updated_at?->equalTo($issued->token->updated_at))->toBeTrue();
});

// ─── Workspace binding in ProjectPolicy ──────────────────────────────────────

test('a token reaches only projects of its workspace, even where its user has a stronger role', function (): void {
    $user = User::factory()->create();
    $team = teamWorkspace($user);
    $personal = $user->personalWorkspace()->firstOrFail();
    $inTeam = Project::factory()->inWorkspace($team)->create();
    $inPersonal = Project::factory()->inWorkspace($personal)->create();

    $user->withAccessToken(issueApiToken($user, $team)->token);

    foreach (['view', 'update', 'deploy', 'cancelDeployment', 'delete'] as $ability) {
        expect(Gate::forUser($user)->allows($ability, $inTeam))->toBeTrue($ability)
            ->and(Gate::forUser($user)->allows($ability, $inPersonal))->toBeFalse($ability);
    }

    // A project moved out of the token's workspace is out of reach at once.
    $inTeam->forceFill(['workspace_id' => $personal->id])->save();

    expect(Gate::forUser($user)->allows('view', $inTeam->fresh()))->toBeFalse();

    // Without the token, the session sees both.
    $session = User::query()->findOrFail($user->id);

    expect(Gate::forUser($session)->allows('view', $inPersonal))->toBeTrue();
});

test('the role is read live: a demotion after creation takes the write abilities away', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = teamWorkspace($owner, [[$member, WorkspaceRole::Member]]);
    $project = Project::factory()->inWorkspace($team)->create();
    $member->withAccessToken(issueApiToken($member, $team, [ApiTokenScope::ProjectsRead, ApiTokenScope::Deploy])->token);

    expect(Gate::forUser($member)->allows('deploy', $project))->toBeTrue();

    WorkspaceMember::query()->where('workspace_id', $team->id)->where('user_id', $member->id)->update(['role' => WorkspaceRole::Viewer]);

    expect(Gate::forUser($member)->allows('deploy', $project))->toBeFalse()
        ->and(Gate::forUser($member)->allows('update', $project))->toBeFalse()
        ->and(Gate::forUser($member)->allows('view', $project))->toBeTrue();
});

test('a token without a workspace, or of another kind, is denied every project ability; a token never creates a project', function (): void {
    $user = User::factory()->create();
    $project = Project::factory()->inWorkspace($user->personalWorkspace()->firstOrFail())->create();

    $user->withAccessToken(issueApiToken($user, workspace: false)->token);

    expect(Gate::forUser($user)->allows('view', $project))->toBeFalse()
        ->and(Gate::forUser($user)->allows('viewAny', Project::class))->toBeFalse();

    $user->withAccessToken(issueApiToken($user)->token);

    expect(Gate::forUser($user)->allows('view', $project))->toBeTrue()
        ->and(Gate::forUser($user)->allows('viewAny', Project::class))->toBeTrue()
        ->and(Gate::forUser($user)->allows('create', Project::class))->toBeFalse();

    // The session marker is not a token.
    $user->withAccessToken(new TransientToken);

    expect(Gate::forUser($user)->allows('create', Project::class))->toBeTrue();
});

test('an admin\'s token gets no bypass on projects of other workspaces', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $foreign = Project::factory()->create();
    $admin->withAccessToken(issueApiToken($admin)->token);

    foreach (['view', 'update', 'deploy', 'suspend', 'unsuspend', 'reconcile'] as $ability) {
        expect(Gate::forUser($admin)->allows($ability, $foreign))->toBeFalse($ability);
    }
});
