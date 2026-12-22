<?php

declare(strict_types=1);

use App\Enums\OAuthProvider;
use App\Http\Requests\Api\V1\Auth\DeleteAccountRequest;
use App\Models\AuditEvent;
use App\Models\OAuthAccount;
use App\Models\User;
use App\Models\UserTwoFactor;
use App\Notifications\Account\TwoFactorNotification;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\Support\ConsoleBrowser;

/*
 * The second step of a login (docs/AUTHENTICATION.md#verifikasi-dua-langkah),
 * over real cookies and database sessions: every request below sees only what
 * the session allows.
 */

uses(LazilyRefreshDatabase::class);

const CHALLENGE = '/api/v1/auth/two-factor-challenge';

beforeEach(function (): void {
    enableTwoFactor();
    Notification::fake();
});

/** Passes the first step of a GitHub login as `$user`. */
function githubFirstStep(ConsoleBrowser $browser, User $user): TestResponse
{
    config([
        'services.github_app.client_id' => 'id',
        'services.github_app.client_secret' => 'secret',
        'services.github_app.redirect' => 'http://api.sakala.localhost:8000/auth/github/callback',
    ]);
    OAuthAccount::factory()->for($user)->create(['provider' => OAuthProvider::Github, 'provider_user_id' => '84290817']);
    Http::fake([
        'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'ghu_test']),
        'https://api.github.com/user' => Http::response(['id' => 84290817, 'login' => 'rani', 'name' => 'Rani', 'avatar_url' => null]),
        'https://api.github.com/user/emails' => Http::response([['email' => $user->email, 'primary' => true, 'verified' => true]]),
    ]);
    $browser->sessionHas(['github_app_oauth_state' => 'state']);

    return $browser->visit('/auth/github/callback?code=code&state=state');
}

/** Passes the first step of a Google login as `$user`. */
function googleFirstStep(ConsoleBrowser $browser, User $user): TestResponse
{
    OAuthAccount::factory()->for($user)->create(['provider' => OAuthProvider::Google, 'provider_user_id' => 'google-1']);
    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-1', 'name' => 'Rani', 'email' => $user->email, 'email_verified' => true,
    ]));

    return $browser->visit('/auth/google/callback');
}

test('a password login stops at the challenge and opens a session only after the code', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    $browser = consoleBrowser();
    $browser->visit('/sanctum/csrf-cookie');
    $before = $browser->sessionId();

    $browser->login($user->email)
        ->assertStatus(202)
        ->assertExactJson(['data' => [
            'code' => 'TWO_FACTOR_REQUIRED',
            'methods' => ['totp', 'recovery_code'],
            'via' => 'password',
            'expires_in' => 300,
        ]]);

    $pending = $browser->sessionId();
    expect($pending)->not->toBe($before)
        ->and($user->fresh()->last_login_at)->toBeNull();
    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
    $browser->json('GET', CHALLENGE)->assertOk()->assertJsonPath('data.via', 'password');

    $this->travel(1)->minutes();
    $browser->json('POST', CHALLENGE, ['code' => totpCode($secret)])
        ->assertOk()
        ->assertJsonPath('data.id', $user->id);

    expect($browser->sessionId())->not->toBe($pending)
        ->and($user->fresh()->last_login_at)->not->toBeNull();
    $browser->json('GET', '/api/v1/auth/user')->assertOk()->assertJsonPath('data.id', $user->id);
    $browser->json('GET', CHALLENGE)->assertConflict()->assertJsonPath('code', 'TWO_FACTOR_CHALLENGE_EXPIRED');
});

test('a provider login stops at the challenge too', function (string $provider): void {
    $user = User::factory()->create(['password' => null, 'last_login_at' => null]);
    $secret = enrolInTwoFactor($user);
    $browser = consoleBrowser();
    $browser->visit('/sanctum/csrf-cookie');
    $before = $browser->sessionId();

    $response = $provider === 'github' ? githubFirstStep($browser, $user) : googleFirstStep($browser, $user);
    $response->assertRedirect(ConsoleBrowser::ORIGIN."/login/verifikasi?via={$provider}");

    expect($browser->sessionId())->not->toBe($before)
        ->and($user->fresh()->last_login_at)->toBeNull()
        ->and($browser->storedSession())->not->toHaveKey(DeleteAccountRequest::OAUTH_AUTHENTICATED_AT);
    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
    $browser->json('GET', CHALLENGE)->assertOk()->assertJsonPath('data.via', $provider);

    $browser->json('POST', CHALLENGE, ['code' => totpCode($secret)])->assertOk();

    $browser->json('GET', '/api/v1/auth/user')->assertOk()->assertJsonPath('data.id', $user->id);
    expect($user->fresh()->last_login_at)->not->toBeNull()
        ->and($browser->storedSession())->toHaveKey(DeleteAccountRequest::OAUTH_AUTHENTICATED_AT);
})->with(['github', 'google']);

test('a pending login opens no signed-in route', function (): void {
    $user = User::factory()->create();
    enrolInTwoFactor($user);
    config(['sakala.rate_limits.api_guest' => 10_000, 'sakala.rate_limits.oauth' => 10_000]);
    $browser = consoleBrowser();
    $browser->login($user->email)->assertStatus(202);
    $session = $browser->sessionId();
    $checked = 0;
    $open = [];

    /** @var Route $route */
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        if (! in_array(Authenticate::class.':web', app('router')->gatherRouteMiddleware($route), true) || $route->getName() === 'api.v1.auth.logout') {
            continue;
        }

        $uri = '/'.preg_replace_callback('/\{(\w+)[^}]*\}/', static function (array $match) use ($route): string {
            $pattern = $route->wheres[$match[1]] ?? '[^/]+';

            return collect([(string) Str::uuid7(), '1', 'sample'])->first(static fn (string $value): bool => preg_match("#^(?:{$pattern})$#", $value) === 1);
        }, $route->uri());
        $method = collect($route->methods())->first(static fn (string $method): bool => $method !== 'HEAD');
        $response = str_starts_with($uri, '/api/') ? $browser->json($method, $uri) : $browser->visit($uri);
        $refused = $response->status() === 401
            || $response->headers->get('Location') === ConsoleBrowser::ORIGIN.'/login'
            // No Origin header: refused before authentication is even reached.
            || $uri === '/broadcasting/auth';

        if (! $refused) {
            $open[] = "{$method} {$uri} => {$response->status()}";
        }

        $checked++;
    }

    expect($checked)->toBeGreaterThan(100)
        ->and($open)->toBe([])
        // The sweep ran on the pending login itself, not on a session lost on the way.
        ->and($browser->sessionId())->toBe($session)
        ->and($browser->storedSession())->toHaveKey('auth.two_factor.pending');
    $browser->json('POST', '/broadcasting/auth', ['channel_name' => "private-users.{$user->id}", 'socket_id' => '1.1'])->assertUnauthorized();
});

test('logout abandons a pending login', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    $browser = consoleBrowser();
    $browser->login($user->email)->assertStatus(202);
    $copy = $browser->stolenCopy();

    $browser->json('POST', '/api/v1/auth/logout')->assertNoContent();

    $browser->json('POST', CHALLENGE, ['code' => totpCode($secret)])->assertConflict();
    $copy->json('POST', CHALLENGE, ['code' => totpCode($secret)])->assertConflict();
    $browser->json('POST', '/api/v1/auth/logout')->assertUnauthorized();
});

test('a pending login expires after five minutes, and failing does not extend it', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    $browser = consoleBrowser();
    $browser->login($user->email)->assertStatus(202);

    $this->travel(299)->seconds();
    $browser->json('POST', CHALLENGE, ['code' => wrongTotpCode($secret)])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'TWO_FACTOR_CODE_INVALID');
    $browser->json('GET', CHALLENGE)->assertOk()->assertJsonPath('data.expires_in', 1);

    $this->travel(1)->seconds();
    $browser->json('POST', CHALLENGE, ['code' => totpCode($secret)])
        ->assertConflict()
        ->assertJsonPath('code', 'TWO_FACTOR_CHALLENGE_EXPIRED');
    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
});

test('a code works once: not at the next login, and not an older one after it', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    $code = totpCode($secret);
    $older = totpCode($secret, -1);

    $first = consoleBrowser();
    $first->login($user->email);
    $first->json('POST', CHALLENGE, ['code' => $code])->assertOk();

    $second = consoleBrowser();
    $second->login($user->email);
    $second->json('POST', CHALLENGE, ['code' => $code])->assertUnprocessable();
    $second->json('POST', CHALLENGE, ['code' => $older])->assertUnprocessable();
    $second->json('POST', CHALLENGE, ['code' => totpCode($secret, 1)])->assertOk();
});

test('a recovery code signs in once, however it is typed', function (): void {
    $user = User::factory()->create();
    enrolInTwoFactor($user, ['7K2QM-X9D4T', 'AAAAA-BBBBB']);

    $first = consoleBrowser();
    $first->login($user->email);
    $first->json('POST', CHALLENGE, ['recovery_code' => ' 7k2qmx9d4t '])->assertOk();
    $first->json('GET', '/api/v1/auth/user')->assertOk();

    $second = consoleBrowser();
    $second->login($user->email);
    $second->json('POST', CHALLENGE, ['recovery_code' => '7K2QM-X9D4T'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'TWO_FACTOR_CODE_INVALID');

    $event = AuditEvent::query()->where('action', 'two_factor.recovery_code_used')->sole();
    expect($event->metadata)->toBe(['remaining' => 1])
        ->and($event->ip_address)->toBeNull();
    Notification::assertSentToTimes($user, TwoFactorNotification::class, 1);
    Notification::assertSentTo($user, TwoFactorNotification::class, fn (TwoFactorNotification $notification): bool => $notification->recoveryCodesRemaining === 1);
});

test('one account cannot use the recovery code of another', function (): void {
    $user = User::factory()->create();
    enrolInTwoFactor($user, ['7K2QM-X9D4T']);
    enrolInTwoFactor(User::factory()->create(), ['AAAAA-BBBBB']);

    $browser = consoleBrowser();
    $browser->login($user->email);
    $browser->json('POST', CHALLENGE, ['recovery_code' => 'AAAAA-BBBBB'])->assertUnprocessable();
});

test('the challenge takes exactly one well-formed code', function (array $body, string $field): void {
    $user = User::factory()->create();
    enrolInTwoFactor($user);
    $browser = consoleBrowser();
    $browser->login($user->email);

    $browser->json('POST', CHALLENGE, $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'nothing' => [[], 'code'],
    'both' => [['code' => '123456', 'recovery_code' => '7K2QM-X9D4T'], 'code'],
    'too short' => [['code' => '12345'], 'code'],
    'an array' => [['code' => ['123456']], 'code'],
    'not a recovery code' => [['recovery_code' => 'hello'], 'recovery_code'],
]);

test('changing or resetting the password ends a pending login', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    $browser = consoleBrowser();
    $browser->login($user->email)->assertStatus(202);

    $token = Password::broker()->createToken($user);
    consoleBrowser()->json('POST', '/api/v1/auth/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'kata-sandi-baru-123',
        'password_confirmation' => 'kata-sandi-baru-123',
    ])->assertNoContent();

    $browser->json('POST', CHALLENGE, ['code' => totpCode($secret)])
        ->assertConflict()
        ->assertJsonPath('code', 'TWO_FACTOR_CHALLENGE_EXPIRED');

    // A reset neither signs in nor removes the second factor.
    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
    $browser->login($user->email, 'kata-sandi-baru-123')->assertStatus(202);
});

test('a password changed while the code is checked does not let the login finish', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    $browser = consoleBrowser();
    $browser->login($user->email)->assertStatus(202);
    beforeNextTransaction(static fn () => User::query()->find($user->id)->forceFill(['password' => 'kata-sandi-baru-123'])->save());

    $browser->json('POST', CHALLENGE, ['code' => totpCode($secret)])
        ->assertConflict()
        ->assertJsonPath('code', 'TWO_FACTOR_CHALLENGE_EXPIRED');
    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
});

test('turning two-factor authentication off ends a pending login instead of completing it', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    $browser = consoleBrowser();
    $browser->login($user->email)->assertStatus(202);
    UserTwoFactor::query()->whereKey($user->id)->delete();

    $browser->json('POST', CHALLENGE, ['code' => totpCode($secret)])->assertConflict();
    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
});

test('starting a challenge signs out whoever was signed in on that session', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();
    enrolInTwoFactor($second);
    $browser = consoleBrowser();
    $browser->login($first->email)->assertOk();

    $browser->login($second->email)->assertStatus(202);

    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
});

test('a wrong password and an unverified email answer as before', function (): void {
    $user = User::factory()->create();
    enrolInTwoFactor($user);
    $unverified = User::factory()->unverified()->create();
    enrolInTwoFactor($unverified);
    $browser = consoleBrowser();

    $wrong = $browser->login($user->email, 'salah')->assertUnauthorized();
    $unknown = $browser->login('tidak-ada@example.test', 'salah')->assertUnauthorized();
    expect($wrong->json('message'))->toBe($unknown->json('message'));
    $browser->login($unverified->email)->assertForbidden()->assertJsonPath('code', 'email_not_verified');
    $browser->json('GET', CHALLENGE)->assertConflict();
});

test('codes are limited per minute per account, across sessions', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    $browsers = [consoleBrowser(), consoleBrowser()];
    array_walk($browsers, static fn (ConsoleBrowser $browser) => $browser->login($user->email)->assertStatus(202));

    foreach (range(1, 5) as $attempt) {
        $browsers[$attempt % 2]->json('POST', CHALLENGE, ['code' => wrongTotpCode($secret)])->assertUnprocessable();
    }

    $browsers[0]->json('POST', CHALLENGE, ['code' => totpCode($secret)])->assertTooManyRequests()->assertHeader('Retry-After');
    $browsers[1]->json('POST', CHALLENGE, ['code' => totpCode($secret)])->assertTooManyRequests();
});

test('codes are limited per minute per address, across accounts', function (): void {
    config(['sakala.rate_limits.two_factor_challenge_ip' => 2]);

    foreach ([422, 422, 429] as $status) {
        $user = User::factory()->create();
        $secret = enrolInTwoFactor($user);
        $browser = consoleBrowser();
        $browser->login($user->email)->assertStatus(202);
        $browser->json('POST', CHALLENGE, ['code' => wrongTotpCode($secret)])->assertStatus($status);
    }
});

test('wrong codes are limited per hour per account, and the owner is told once', function (): void {
    config(['sakala.rate_limits.two_factor_failures' => 12]);
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);

    foreach (range(1, 12) as $attempt) {
        $browser = consoleBrowser();
        $browser->login($user->email)->assertStatus(202);
        $browser->json('POST', CHALLENGE, ['code' => wrongTotpCode($secret)])->assertUnprocessable();
        Notification::assertSentToTimes($user, TwoFactorNotification::class, $attempt >= 10 ? 1 : 0);
        $this->travel(20)->seconds();
    }

    $browser = consoleBrowser();
    $browser->login($user->email)->assertStatus(202);
    $browser->json('POST', CHALLENGE, ['code' => totpCode($secret)])->assertTooManyRequests()->assertHeader('Retry-After');

    $this->travel(1)->hours();
    $browser->login($user->email)->assertStatus(202);
    $browser->json('POST', CHALLENGE, ['code' => totpCode($secret)])->assertOk();
});

test('right codes do not use up the hourly budget', function (): void {
    config(['sakala.rate_limits.two_factor_failures' => 1]);
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);

    foreach (range(1, 3) as $login) {
        $browser = consoleBrowser();
        $browser->login($user->email)->assertStatus(202);
        $browser->json('POST', CHALLENGE, ['code' => totpCode($secret)])->assertOk();
        $this->travel(30)->seconds();
    }
});

test('without two-factor authentication a login is what it was', function (bool $enabled): void {
    config(['sakala.two_factor.enabled' => $enabled]);
    $user = User::factory()->create();
    $browser = consoleBrowser();

    $response = $browser->login($user->email)->assertOk()->assertJsonPath('data.id', $user->id);

    expect(array_keys($response->json('data')))->toBe([
        'id', 'name', 'username', 'email', 'avatar_url', 'role', 'onboarding_source', 'onboarding_role',
        'onboarding_completed_at', 'last_login_at', 'has_password', 'pending_email', 'created_at', 'legal_acceptance_required',
    ])->and(collect($response->headers->getCookies())->filter(static fn ($cookie): bool => str_starts_with($cookie->getName(), 'remember_')))->toBeEmpty();
    $browser->json('GET', '/api/v1/auth/user')->assertOk();
    $browser->json('POST', '/api/v1/auth/logout')->assertNoContent();
    $browser->json('POST', '/api/v1/auth/logout')->assertUnauthorized();
})->with(['flag on' => true, 'flag off' => false]);

test('with the flag off an enrolled account is still challenged, and gets in', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    config(['sakala.two_factor.enabled' => false]);
    $browser = consoleBrowser();

    $browser->login($user->email)->assertStatus(202);
    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
    $browser->json('POST', CHALLENGE, ['code' => totpCode($secret)])->assertOk();
    $browser->json('GET', '/api/v1/auth/user')->assertOk();
});

test('a secret that was never confirmed does not change signing in', function (): void {
    $user = User::factory()->create();
    enrolInTwoFactor($user);
    $user->twoFactor()->update(['confirmed_at' => null, 'pending_expires_at' => now()->addMinutes(15)]);

    consoleBrowser()->login($user->email)->assertOk();
});

test('nothing outside ConsoleLogin and LoginAction signs anyone in', function (): void {
    $callers = [];

    foreach (File::allFiles([app_path(), base_path('routes')]) as $file) {
        if (preg_match('/(->|::)(login|loginUsingId|attemptWhen|onceUsingId|setUser)\(\s*[^)\s]|(guard|Auth::guard\([^)]*\))->(attempt|once)\(|Auth::(attempt|once)\(/', $file->getContents()) === 1) {
            $callers[] = $file->getFilename();
        }
    }

    sort($callers);
    expect($callers)->toBe(['ConsoleLogin.php', 'LoginAction.php']);
});
