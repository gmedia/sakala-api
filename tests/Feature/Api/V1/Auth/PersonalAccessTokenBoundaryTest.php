<?php

declare(strict_types=1);

use App\Actions\Auth\DeleteAccountAction;
use App\Actions\Workspace\WorkspaceOwnership;
use App\Enums\AgentAuthStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceRole;
use App\Exceptions\Auth\AdminAccountDeletionException;
use App\Exceptions\Workspace\TeamLimitExceededException;
use App\Http\Middleware\AuthenticateConsoleSession;
use App\Models\AgentNode;
use App\Models\EdgeToken;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Support\TestingPreventRequestForgery;

/*
 * Personal access tokens (api #130) are managed from the Console (PR B) and
 * used only on the token API `/api/token/v1` (PR C, tests in
 * tests/Feature/Api/Token). These tests pin the boundary around it: every
 * Console and admin route takes the session only, no other route accepts
 * `auth:sanctum`, a valid bearer token is refused everywhere else, and a
 * token never carries admin powers or leaves its workspace.
 */

uses(LazilyRefreshDatabase::class);

const PAT_BOUNDARY_CONSOLE_ORIGIN = 'https://app.sakala.dev';

/** URI prefixes that only the Console session may reach. */
const PAT_BOUNDARY_SESSION_PREFIXES = [
    'api/v1/app',
    'api/v1/auth',
    'api/v1/admin',
    'api/v1/onboarding',
    'api/agent/v1/agents',
];

/** Routes under those prefixes used before signing in. */
const PAT_BOUNDARY_GUEST_ROUTES = [
    'api.v1.auth.email.verification-notification',
    'api.v1.auth.login',
    'api.v1.auth.options',
    'api.v1.auth.password.forgot',
    'api.v1.auth.password.reset',
    'api.v1.auth.register',
    'api.v1.auth.two-factor-challenge.show',
    'api.v1.auth.two-factor-challenge.store',
];

/** @return list<string> resolved `Authenticate` middleware of the route, e.g. `…\Authenticate:web` */
function patBoundaryAuthMiddleware(Route $route): array
{
    return array_values(array_filter(
        app('router')->gatherRouteMiddleware($route),
        static fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, Authenticate::class),
    ));
}

/** @return list<Route> */
function patBoundarySessionRoutes(): array
{
    return array_values(array_filter(
        app('router')->getRoutes()->getRoutes(),
        static fn (Route $route): bool => Str::startsWith($route->uri(), PAT_BOUNDARY_SESSION_PREFIXES)
            && ! in_array($route->getName(), PAT_BOUNDARY_GUEST_ROUTES, true),
    ));
}

/** A concrete URI for the route, each parameter filled with a value its constraint accepts. */
function patBoundaryUri(Route $route): string
{
    $uri = $route->uri();

    foreach ($route->parameterNames() as $name) {
        $pattern = $route->wheres[$name] ?? '[^/]+';
        $value = collect([(string) Str::uuid7(), '1', 'sample'])
            ->first(static fn (string $candidate): bool => preg_match('#^(?:'.$pattern.')$#', $candidate) === 1);

        expect($value)->not->toBeNull("No sample value fits {$name} in {$uri}");

        $uri = preg_replace('#\{'.preg_quote($name, '#').'(?::[^}]+)?\??\}#', (string) $value, $uri);
    }

    return '/'.$uri;
}

function patBoundaryMethod(Route $route): string
{
    return collect($route->methods())->first(static fn (string $method): bool => $method !== 'HEAD');
}

/** A request with no state left over from an earlier one, as a new PHP process would see it. */
function patBoundaryNextRequest(object $test): object
{
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    auth()->forgetGuards();
    $test->flushHeaders();
    (function (): void {
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
    })->call($test);

    return $test->withCredentials();
}

/**
 * Logs in the way the Console does and returns the request to send next,
 * carrying the session and CSRF cookies.
 */
function patBoundaryConsoleSession(object $test, User $user): object
{
    $csrf = patBoundaryNextRequest($test)->withHeader('Origin', PAT_BOUNDARY_CONSOLE_ORIGIN)->get('/sanctum/csrf-cookie');
    $xsrf = $csrf->getCookie('XSRF-TOKEN', false);
    $session = $csrf->getCookie('__Host-sakala-api-session', false);

    $login = patBoundaryNextRequest($test)->withHeader('Origin', PAT_BOUNDARY_CONSOLE_ORIGIN)
        ->withHeader('X-XSRF-TOKEN', $xsrf->getValue())
        ->withUnencryptedCookie($xsrf->getName(), $xsrf->getValue())
        ->withUnencryptedCookie($session->getName(), $session->getValue())
        ->postJson(route('api.v1.auth.login'), ['email' => $user->email, 'password' => 'password'])
        ->assertOk();

    /** @var Cookie $loggedInSession */
    $loggedInSession = $login->getCookie('__Host-sakala-api-session', false);
    /** @var Cookie $loggedInXsrf */
    $loggedInXsrf = $login->getCookie('XSRF-TOKEN', false);

    return patBoundaryNextRequest($test)->withHeader('Origin', PAT_BOUNDARY_CONSOLE_ORIGIN)
        ->withHeader('X-XSRF-TOKEN', $loggedInXsrf->getValue())
        ->withUnencryptedCookie($loggedInXsrf->getName(), $loggedInXsrf->getValue())
        ->withUnencryptedCookie($loggedInSession->getName(), $loggedInSession->getValue());
}

function patBoundaryAdmin(): User
{
    return User::factory()->create(['role' => UserRole::Admin]);
}

/** The admin as a token request would hand them to policies: with a personal access token for their personal workspace attached. */
function patBoundaryAdminWithToken(): User
{
    $admin = patBoundaryAdmin();
    $admin->withAccessToken(issueApiToken($admin)->token);

    return $admin;
}

// ─── Route table ─────────────────────────────────────────────────────────────

test('every Console, admin and agent provisioning route takes the session only', function (): void {
    $routes = patBoundarySessionRoutes();
    $wrong = [];

    foreach ($routes as $route) {
        $auth = patBoundaryAuthMiddleware($route);

        if ($auth !== [Authenticate::class.':web']) {
            $wrong[] = $route->uri().' => '.json_encode($auth);
        }
    }

    // Guards the filter itself: these groups hold well over a hundred routes.
    expect(count($routes))->toBeGreaterThan(100)
        ->and($wrong)->toBe([]);
});

test('the guest routes left out of the session sweep are only the sign-in ones', function (): void {
    foreach (PAT_BOUNDARY_GUEST_ROUTES as $name) {
        $route = app('router')->getRoutes()->getByName($name);

        expect($route)->not->toBeNull($name)
            ->and(patBoundaryAuthMiddleware($route))->toBe([]);
    }
});

test('no route outside the token API accepts a personal access token', function (): void {
    $sanctum = [];

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        // The token API (PR C) is the one place that does; TokenApiRouteTableTest pins it.
        if (Str::startsWith($route->uri(), 'api/token/')) {
            continue;
        }

        foreach (patBoundaryAuthMiddleware($route) as $middleware) {
            if ($middleware !== Authenticate::class.':web') {
                $sanctum[] = $route->uri().' => '.$middleware;
            }
        }
    }

    expect($sanctum)->toBe([]);
});

test('Sanctum is bearer only and stores new tokens with the secret-scanning prefix', function (): void {
    $config = require base_path('config/sanctum.php');

    expect($config['guard'])->toBe([])
        // Sanctum's own session check reads `guard`; this one keeps checking `web`.
        ->and($config['middleware']['authenticate_session'])->toBe(AuthenticateConsoleSession::class)
        ->and($config['last_used_at'])->toBeFalse()
        ->and(config('sanctum.token_prefix'))->toBe('skl_pat_');

    $plain = User::factory()->create()->createToken('cli')->plainTextToken;

    expect(Str::after($plain, '|'))->toMatch('/^skl_pat_[A-Za-z0-9]{40}[0-9a-f]{8}$/');
});

// ─── A bearer token is refused everywhere ────────────────────────────────────

/**
 * A route that only this file registers, the way the token API will: proves
 * the tokens used here do authenticate where `auth:sanctum` is asked for.
 */
function patBoundaryRegisterSanctumProbe(): string
{
    app('router')->middleware(['api', 'auth:sanctum'])->get('api/pat-boundary-probe', static fn (Request $request): array => [
        'id' => $request->user()?->id,
        'is_admin' => $request->user()?->isAdmin(),
        'through_token' => $request->user()?->actsThroughAccessToken(),
    ]);

    return '/api/pat-boundary-probe';
}

test('a personal access token of an admin gets 401 on every session route', function (): void {
    enableApiTokens();
    $admin = patBoundaryAdmin();
    $token = issueApiToken($admin)->plainTextToken;
    $notRefused = [];

    // Control: the same token authenticates on an `auth:sanctum` route, as a
    // non-admin, and does not write `last_used_at`.
    $this->withToken($token)->getJson(patBoundaryRegisterSanctumProbe())
        ->assertOk()
        ->assertExactJson(['id' => $admin->id, 'is_admin' => false, 'through_token' => true]);

    foreach (patBoundarySessionRoutes() as $route) {
        $method = patBoundaryMethod($route);
        $uri = patBoundaryUri($route);

        auth()->forgetGuards();
        $status = $this->withToken($token)->json($method, $uri)->status();

        if ($status !== 401) {
            $notRefused[] = "{$method} {$uri} => {$status}";
        }
    }

    expect($notRefused)->toBe([])
        ->and(AgentNode::query()->count())->toBe(0)
        // Only the control request recorded a use, and none of the routes
        // changed the token (creating, regenerating, revoking).
        ->and(PersonalAccessToken::query()->count())->toBe(1);
});

test('the Console session does not authenticate on an auth:sanctum route', function (): void {
    $uri = patBoundaryRegisterSanctumProbe();

    $this->actingAs(patBoundaryAdmin(), 'web')
        ->withHeader('Origin', PAT_BOUNDARY_CONSOLE_ORIGIN)
        ->getJson($uri)
        ->assertUnauthorized();
});

test('a personal access token sent from the Console origin is still refused', function (): void {
    enableApiTokens();
    $token = issueApiToken(patBoundaryAdmin())->plainTextToken;

    $this->withHeader('Origin', PAT_BOUNDARY_CONSOLE_ORIGIN)
        ->withToken($token)
        ->getJson('/api/agent/v1/agents')
        ->assertUnauthorized();

    auth()->forgetGuards();

    $this->withHeader('Origin', PAT_BOUNDARY_CONSOLE_ORIGIN)
        ->withToken($token)
        ->getJson(route('api.v1.auth.user'))
        ->assertUnauthorized();
});

// ─── The session keeps working ───────────────────────────────────────────────

describe('with a real Console session', function (): void {
    beforeEach(function (): void {
        config()->set('session.driver', 'database');
        config()->set('session.cookie', '__Host-sakala-api-session');
        config()->set('session.domain', null);
        config()->set('session.secure', true);
        config()->set('session.xsrf_cookie_domain', '.sakala.dev');
        config()->set('sanctum.stateful', ['app.sakala.dev']);
        config()->set('cors.allowed_origins', [PAT_BOUNDARY_CONSOLE_ORIGIN]);
        config()->set('sanctum.middleware.validate_csrf_token', TestingPreventRequestForgery::class);
    });

    test('an admin provisions, lists and revokes an agent node', function (): void {
        $admin = patBoundaryAdmin();

        $created = patBoundaryConsoleSession($this, $admin)
            ->postJson('/api/agent/v1/agents', ['name' => 'node-session'])
            ->assertCreated();

        $id = $created->json('data.id');

        patBoundaryConsoleSession($this, $admin)
            ->getJson('/api/agent/v1/agents')
            ->assertOk()
            ->assertJsonPath('data.0.id', $id);

        patBoundaryConsoleSession($this, $admin)
            ->postJson("/api/agent/v1/agents/{$id}/revoke", ['reason' => 'retired'])
            ->assertNoContent();

        expect(AgentNode::query()->findOrFail($id)->auth_status)->toBe(AgentAuthStatus::Revoked);
    });

    test('a user who is not an admin gets 403, not 401, on agent provisioning', function (): void {
        patBoundaryConsoleSession($this, User::factory()->create())
            ->postJson('/api/agent/v1/agents', ['name' => 'node-session'])
            ->assertForbidden();
    });

    test('an admin reaches admin routes and the Console reaches its own', function (): void {
        $admin = patBoundaryAdmin();

        patBoundaryConsoleSession($this, $admin)
            ->getJson(route('api.v1.auth.user'))
            ->assertOk()
            ->assertJsonPath('data.id', $admin->id);

        patBoundaryConsoleSession($this, $admin)
            ->getJson('/api/v1/admin/users')
            ->assertOk();

        patBoundaryConsoleSession($this, $admin)
            ->getJson(route('projects.index'))
            ->assertOk();
    });

    test('the same admin with a bearer token instead of the session is refused', function (): void {
        enableApiTokens();
        $admin = patBoundaryAdmin();
        $token = issueApiToken($admin)->plainTextToken;

        patBoundaryNextRequest($this)
            ->withToken($token)
            ->postJson('/api/agent/v1/agents', ['name' => 'node-token'])
            ->assertUnauthorized();

        expect(AgentNode::query()->count())->toBe(0);
    });
});

// ─── Admin powers stay with the session ──────────────────────────────────────

test('an admin is an admin on the session and not through a personal access token', function (): void {
    $admin = patBoundaryAdmin();

    expect($admin->isAdmin())->toBeTrue()
        ->and($admin->actsThroughAccessToken())->toBeFalse();

    // Sanctum marks a session request with a TransientToken; still the session.
    $admin->withAccessToken(new TransientToken);

    expect($admin->isAdmin())->toBeTrue()
        ->and($admin->actsThroughAccessToken())->toBeFalse();

    $admin->withAccessToken($admin->createToken('cli')->accessToken);

    expect($admin->isAdmin())->toBeFalse()
        ->and($admin->actsThroughAccessToken())->toBeTrue()
        ->and(Gate::forUser($admin)->allows('admin'))->toBeFalse();
});

test('an admin token gets no project bypass, and a member token keeps the role answer', function (): void {
    $admin = patBoundaryAdminWithToken();
    $foreign = Project::factory()->create();

    foreach (['view', 'update', 'delete', 'deploy', 'cancelDeployment', 'suspend', 'unsuspend', 'reconcile'] as $ability) {
        expect(Gate::forUser($admin)->allows($ability, $foreign))->toBeFalse($ability);
    }

    $member = User::factory()->create();
    $workspace = Workspace::factory()->withMember($member, WorkspaceRole::Member)->create();
    $own = Project::factory()->inWorkspace($workspace)->create();
    $member->withAccessToken(issueApiToken($member, $workspace)->token);

    expect(Gate::forUser($member)->allows('view', $own))->toBeTrue()
        ->and(Gate::forUser($member)->allows('deploy', $own))->toBeTrue()
        ->and(Gate::forUser($member)->allows('view', $foreign))->toBeFalse();
});

test('an admin token gets no admin answer from the agent node and Edge policies', function (): void {
    $admin = patBoundaryAdminWithToken();
    $node = AgentNode::factory()->create();

    expect(Gate::forUser($admin)->allows('viewAny', AgentNode::class))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('create', AgentNode::class))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('view', $node))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('update', $node))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('delete', $node))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('viewAny', EdgeToken::class))->toBeFalse();

    $sessionAdmin = patBoundaryAdmin();

    expect(Gate::forUser($sessionAdmin)->allows('viewAny', AgentNode::class))->toBeTrue()
        ->and(Gate::forUser($sessionAdmin)->allows('viewAny', EdgeToken::class))->toBeTrue();
});

test('an admin token does not lift the team cap, which is checked on a freshly locked row', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin, 'max_owned_teams' => 0]);

    DB::transaction(static fn () => WorkspaceOwnership::ensureCanOwnAnotherTeam($admin));

    $admin->withAccessToken($admin->createToken('cli')->accessToken);

    expect(fn () => DB::transaction(static fn () => WorkspaceOwnership::ensureCanOwnAnotherTeam($admin)))
        ->toThrow(TeamLimitExceededException::class);
});

test('an admin account stays protected from deletion when the request carries a token', function (): void {
    // A guard that restricts admins asks for the role, not isAdmin().
    $admin = patBoundaryAdminWithToken();

    expect(fn () => app(DeleteAccountAction::class)->handle($admin))
        ->toThrow(AdminAccountDeletionException::class);
});
