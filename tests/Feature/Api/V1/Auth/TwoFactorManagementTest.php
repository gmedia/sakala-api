<?php

declare(strict_types=1);

use App\Enums\OAuthProvider;
use App\Models\AuditEvent;
use App\Models\OAuthAccount;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\UserRecoveryCode;
use App\Models\UserTwoFactor;
use App\Notifications\Account\TwoFactorNotification;
use App\Services\Auth\RecentAuthentication;
use App\Services\Auth\RecoveryCodes;
use App\Services\Auth\SessionGeneration;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ConsoleBrowser;

/* Enrolling, renewing recovery codes, turning it off, and confirming again (docs/AUTHENTICATION.md#verifikasi-dua-langkah). */

uses(LazilyRefreshDatabase::class);

const TWO_FACTOR = '/api/v1/auth/two-factor';

beforeEach(function (): void {
    enableTwoFactor();
    Notification::fake();
});

function signedInBrowser(User $user, ?string $secret = null): ConsoleBrowser
{
    $browser = consoleBrowser();
    $response = $browser->login($user->email);

    if ($secret !== null) {
        $response->assertStatus(202);
        $browser->json('POST', '/api/v1/auth/two-factor-challenge', ['code' => totpCode($secret)])->assertOk();

        return $browser;
    }

    $response->assertOk();

    return $browser;
}

/** @return list<string> */
function twoFactorNotices(User $user): array
{
    return Notification::sent($user, TwoFactorNotification::class)->map(static fn (TwoFactorNotification $sent): string => $sent->notice->value)->all();
}

test('enrolling turns two-factor authentication on with the first code', function (): void {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    $browser->json('GET', TWO_FACTOR)->assertOk()->assertExactJson(['data' => [
        'available' => true,
        'required' => false,
        'required_by' => [],
        'enabled' => false,
        'confirmed_at' => null,
        'recovery_codes_generated_at' => null,
        'recovery_codes_remaining' => 0,
    ]]);

    $enrolment = $browser->json('POST', TWO_FACTOR)->assertOk();
    $secret = $enrolment->json('data.secret');
    expect($enrolment->headers->get('Cache-Control'))->toContain('no-store')
        ->and($enrolment->json('data.otpauth_uri'))->toContain("secret={$secret}")
        ->and($enrolment->json('data.expires_at'))->toBe(now()->addMinutes(15)->toAtomString())
        ->and($user->hasTwoFactorEnabled())->toBeFalse();

    $browser->json('POST', TWO_FACTOR.'/confirm', ['code' => wrongTotpCode($secret)])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'TWO_FACTOR_CODE_INVALID');
    $before = $browser->sessionId();
    $confirmed = $browser->json('POST', TWO_FACTOR.'/confirm', ['code' => totpCode($secret)])->assertOk();
    $codes = $confirmed->json('data.recovery_codes');

    expect($codes)->toHaveCount(10)
        ->and($confirmed->headers->get('Cache-Control'))->toContain('no-store')
        ->and($browser->sessionId())->not->toBe($before)
        ->and(twoFactorNotices($user))->toBe(['enabled']);
    $browser->json('GET', TWO_FACTOR)->assertOk()
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.recovery_codes_remaining', 10);

    // At rest: the secret encrypted, the codes hashed, neither in the audit trail.
    $row = DB::table('user_two_factor')->sole();
    $hashes = UserRecoveryCode::query()->pluck('code_hash');
    $audit = AuditEvent::query()->where('action', 'like', 'two_factor.%')->sole();
    expect($row->secret)->not->toContain($secret)
        ->and($hashes)->toHaveCount(10)
        ->and($hashes->every(static fn (string $hash): bool => Hash::isHashed($hash)))->toBeTrue()
        ->and(json_encode(UserTwoFactor::query()->sole()))->not->toContain($secret)
        ->and($audit->action)->toBe('two_factor.enabled')
        ->and($audit->metadata)->toBe([])
        ->and($audit->ip_address)->toBeNull();

    // The code that confirmed is spent: it does not also pass the next login.
    $next = consoleBrowser();
    $next->login($user->email)->assertStatus(202);
    $next->json('POST', '/api/v1/auth/two-factor-challenge', ['code' => totpCode($secret)])->assertUnprocessable();
    $next->json('POST', '/api/v1/auth/two-factor-challenge', ['recovery_code' => $codes[9]])->assertOk();
});

test('enrolling ends every other session and keeps API tokens', function (?string $password): void {
    $user = User::factory()->create();
    issueApiToken($user);
    $other = signedInBrowser($user);
    $browser = signedInBrowser($user);
    $thief = $browser->stolenCopy();
    // Without a password there is no hash to compare; the generation must do it alone.
    $user->forceFill(['password' => $password === null ? null : $user->password])->save();
    DB::table('sessions')->get()->each(function (object $session) use ($password): void {
        if ($password === null) {
            $payload = json_decode((string) base64_decode($session->payload, true), true);
            unset($payload['password_hash_web']);
            DB::table('sessions')->where('id', $session->id)->update(['payload' => base64_encode((string) json_encode($payload))]);
        }
    });
    $other->json('GET', '/api/v1/auth/user')->assertOk();

    $secret = $browser->json('POST', TWO_FACTOR)->assertOk()->json('data.secret');
    $browser->json('POST', TWO_FACTOR.'/confirm', ['code' => totpCode($secret)])->assertOk();

    $browser->json('GET', '/api/v1/auth/user')->assertOk();
    // Browser routes and channel authorization do not run Sanctum's session check.
    expect($other->visit('/auth/github/install')->headers->get('Location'))->toBe(ConsoleBrowser::ORIGIN.'/login');
    $other->json('GET', '/api/v1/auth/user')->assertUnauthorized();
    $thief->json('GET', '/api/v1/auth/user')->assertUnauthorized();
    expect(PersonalAccessToken::query()->ownedBy($user)->count())->toBe(1);
})->with(['with a password' => 'password', 'provider account' => null]);

test('a superseded session cannot authorize a private channel', function (): void {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    $channel = ['channel_name' => "private-users.{$user->id}", 'socket_id' => '1.1'];
    $browser->json('POST', '/broadcasting/auth', $channel)->assertOk();

    SessionGeneration::advance($user);

    $browser->json('POST', '/broadcasting/auth', $channel)->assertUnauthorized();
});

test('a login that read the account before enrolment finished does not survive it', function (): void {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    // What a login racing the confirmation leaves behind: the old number, stored after the raise.
    SessionGeneration::advance($user);
    enrolInTwoFactor($user);

    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
});

test('a password reset during enrolment stops it, and ends the session that was enrolling', function (): void {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    $secret = $browser->json('POST', TWO_FACTOR)->json('data.secret');
    beforeNextTransaction(static fn () => User::query()->find($user->id)->forceFill(['password' => 'kata-sandi-baru-123'])->save());

    $browser->json('POST', TWO_FACTOR.'/confirm', ['code' => totpCode($secret)])->assertUnauthorized();

    expect($user->hasTwoFactorEnabled())->toBeFalse();
    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
    consoleBrowser()->login($user->email, 'kata-sandi-baru-123')->assertOk();
});

test('a password reset right after enrolment commits still ends the session that enrolled', function (): void {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    $secret = $browser->json('POST', TWO_FACTOR)->json('data.secret');
    $done = false;
    Event::listen(TransactionCommitted::class, static function () use (&$done, $user): void {
        if (! $done && $user->hasTwoFactorEnabled()) {
            $done = true;
            User::query()->find($user->id)->forceFill(['password' => 'kata-sandi-baru-123'])->save();
        }
    });

    $browser->json('POST', TWO_FACTOR.'/confirm', ['code' => totpCode($secret)])->assertOk();

    expect($done)->toBeTrue();
    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
});

test('a session from before enrolment cannot touch the factor that was just confirmed', function (string $method, string $uri): void {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    // The rate limiter counts the request after its session was accepted, and
    // before the action looks at the factor.
    $done = false;
    Event::listen(KeyWritten::class, static function () use (&$done, $user): void {
        if (! $done) {
            $done = true;
            enrolInTwoFactor($user, ['7K2QM-X9D4T']);
            SessionGeneration::advance(User::query()->find($user->id));
        }
    });

    $browser->json($method, $uri)->assertUnauthorized();

    expect($user->hasTwoFactorEnabled())->toBeTrue()
        ->and(app(RecoveryCodes::class)->match($user, '7K2QM-X9D4T'))->not->toBeNull();
    consoleBrowser()->login($user->email)->assertStatus(202);
})->with([
    'disable' => ['DELETE', TWO_FACTOR],
    'regenerate' => ['POST', TWO_FACTOR.'/recovery-codes'],
]);

test('a new secret replaces an unconfirmed one, and expires', function (): void {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    $first = $browser->json('POST', TWO_FACTOR)->json('data.secret');
    $second = $browser->json('POST', TWO_FACTOR)->json('data.secret');
    expect($second)->not->toBe($first);

    $browser->json('POST', TWO_FACTOR.'/confirm', ['code' => totpCode($first)])->assertUnprocessable();
    $this->travel(15)->minutes();
    $browser->json('POST', TWO_FACTOR.'/confirm', ['code' => totpCode($second)])
        ->assertConflict()
        ->assertJsonPath('code', 'TWO_FACTOR_ENROLMENT_EXPIRED');

    $this->artisan('model:prune', ['--model' => [UserTwoFactor::class]]);
    expect(UserTwoFactor::query()->count())->toBe(0);
});

test('pruning leaves confirmed and waiting secrets alone', function (): void {
    enrolInTwoFactor(User::factory()->create());
    signedInBrowser(User::factory()->create())->json('POST', TWO_FACTOR)->assertOk();

    $this->artisan('model:prune', ['--model' => [UserTwoFactor::class]]);

    expect(UserTwoFactor::query()->count())->toBe(2);
});

test('an enrolled account cannot enrol again over its secret', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    $browser = signedInBrowser($user, $secret);

    $browser->json('POST', TWO_FACTOR)->assertConflict()->assertJsonPath('code', 'TWO_FACTOR_ALREADY_ENABLED');
    $browser->json('POST', TWO_FACTOR.'/confirm', ['code' => totpCode($secret, 1)])->assertConflict()->assertJsonPath('code', 'TWO_FACTOR_ALREADY_ENABLED');
    expect($user->twoFactor()->sole()->secret)->toBe($secret);
});

test('changing two-factor settings needs a recent confirmation', function (): void {
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    $this->travel(16)->minutes();

    $browser->json('POST', TWO_FACTOR)->assertForbidden()->assertExactJson([
        'message' => 'Demi keamanan, konfirmasi dulu bahwa ini kamu, lalu ulangi langkah ini.',
        'code' => 'REAUTHENTICATION_REQUIRED',
        'methods' => ['password'],
        'providers' => [],
    ]);
    $browser->json('POST', '/api/v1/auth/confirm', ['password' => 'salah'])->assertUnprocessable()->assertJsonValidationErrors('password');
    $browser->json('POST', TWO_FACTOR)->assertForbidden();
    $browser->json('POST', '/api/v1/auth/confirm', ['password' => 'password'])
        ->assertOk()
        ->assertExactJson(['data' => ['expires_at' => now()->addMinutes(15)->toAtomString()]]);
    $this->travel(1)->minutes();
    $browser->json('POST', TWO_FACTOR)->assertOk();
});

test('an enrolled account confirms with its second factor, never its password alone', function (string $method, string $uri): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user, ['7K2QM-X9D4T']);
    $browser = signedInBrowser($user, $secret);
    $this->travel(16)->minutes();

    $browser->json($method, $uri)->assertForbidden()->assertJsonPath('methods', ['totp', 'recovery_code']);
    $browser->json('POST', '/api/v1/auth/confirm', ['password' => 'password'])
        ->assertForbidden()
        ->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED');
    $browser->json($method, $uri)->assertForbidden();
    $this->travel(1)->minutes();
    $browser->json('POST', '/api/v1/auth/confirm', ['code' => totpCode($secret)])->assertOk();
    $browser->json($method, $uri)->assertSuccessful();
})->with([
    'regenerate' => ['POST', TWO_FACTOR.'/recovery-codes'],
    'disable' => ['DELETE', TWO_FACTOR],
]);

test('a recovery code confirms too, and is spent', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user, ['7K2QM-X9D4T']);
    $browser = signedInBrowser($user, $secret);

    $browser->json('POST', '/api/v1/auth/confirm', ['recovery_code' => '7K2QM-X9D4T'])->assertOk();
    $browser->json('POST', '/api/v1/auth/confirm', ['recovery_code' => '7K2QM-X9D4T'])->assertUnprocessable();
});

test('wrong codes when confirming count toward the hourly budget of logins', function (): void {
    config(['sakala.rate_limits.two_factor_failures' => 1]);
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    $browser = signedInBrowser($user, $secret);

    $browser->json('POST', '/api/v1/auth/confirm', ['code' => wrongTotpCode($secret)])->assertUnprocessable();
    $browser->json('POST', '/api/v1/auth/confirm', ['code' => totpCode($secret, 1)])->assertTooManyRequests();
});

test('refusals and retries leave the budget for confirming alone, and wrong passwords still share it', function (): void {
    config(['sakala.rate_limits.account_security' => 3]);
    $user = User::factory()->create();
    $browser = signedInBrowser($user);
    $this->travel(16)->minutes();

    foreach (range(1, 5) as $attempt) {
        $browser->json('POST', TWO_FACTOR)->assertForbidden();
    }

    // Guesses at a password count together, whichever endpoint checks them.
    $browser->json('POST', '/api/v1/auth/confirm', ['password' => 'salah'])->assertUnprocessable();
    $browser->json('PUT', '/api/v1/auth/password', ['current_password' => 'salah', 'password' => 'KataSandiBaru123', 'password_confirmation' => 'KataSandiBaru123'])->assertUnprocessable();
    $browser->json('POST', '/api/v1/auth/confirm', ['password' => 'password'])->assertOk();
    $browser->json('POST', '/api/v1/auth/confirm', ['password' => 'password'])->assertTooManyRequests();
    $browser->json('POST', TWO_FACTOR)->assertOk();
});

test('changes to two-factor settings have a limit of their own', function (): void {
    config(['sakala.rate_limits.two_factor_settings' => 2]);
    $browser = signedInBrowser(User::factory()->create());

    $browser->json('POST', TWO_FACTOR)->assertOk();
    $browser->json('POST', TWO_FACTOR)->assertOk();
    $browser->json('POST', TWO_FACTOR)->assertTooManyRequests();
    $browser->json('POST', '/api/v1/auth/confirm', ['password' => 'password'])->assertOk();
});

test('a provider account without a second factor confirms by signing in again', function (): void {
    $user = User::factory()->create(['password' => null]);
    foreach ([OAuthProvider::Google, OAuthProvider::Github] as $provider) {
        OAuthAccount::factory()->for($user)->create(['provider' => $provider]);
    }
    $other = OAuthAccount::factory()->create();
    expect($other->user_id)->not->toBe($user->id);
    $this->actingAs($user, 'web')->withSession([RecentAuthentication::SESSION_KEY => now()->subMinutes(16)->getTimestamp()]);

    $this->withHeader('Origin', 'http://app.sakala.localhost:5173');
    config(['sanctum.stateful' => ['app.sakala.localhost:5173']]);
    $this->postJson(TWO_FACTOR)->assertForbidden()
        ->assertJsonPath('methods', ['login'])
        ->assertJsonPath('providers', ['github', 'google']);
    OAuthAccount::query()->whereBelongsTo($user)->where('provider', OAuthProvider::Github)->delete();
    $this->postJson(TWO_FACTOR)->assertForbidden()->assertJsonPath('providers', ['google']);
    $this->postJson('/api/v1/auth/confirm', ['password' => 'apa saja'])->assertForbidden()->assertJsonPath('methods', ['login']);
});

test('regenerating replaces every recovery code', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user, ['7K2QM-X9D4T']);
    $browser = signedInBrowser($user, $secret);

    $response = $browser->json('POST', TWO_FACTOR.'/recovery-codes')->assertOk();
    $codes = $response->json('data.recovery_codes');

    expect($codes)->toHaveCount(10)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(app(RecoveryCodes::class)->match($user, '7K2QM-X9D4T'))->toBeNull()
        ->and(app(RecoveryCodes::class)->match($user, $codes[0]))->not->toBeNull()
        ->and(twoFactorNotices($user))->toBe(['recovery_codes_regenerated'])
        ->and(AuditEvent::query()->where('action', 'two_factor.recovery_codes_regenerated')->count())->toBe(1);
    $browser->json('GET', '/api/v1/auth/user')->assertOk();
});

test('disabling removes the factor, every session, and every API token', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user, ['7K2QM-X9D4T']);
    issueApiToken($user);
    $browser = signedInBrowser($user, $secret);
    $this->travel(30)->seconds();
    $other = signedInBrowser($user, $secret);

    $browser->json('DELETE', TWO_FACTOR)->assertNoContent();

    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
    $other->json('GET', '/api/v1/auth/user')->assertUnauthorized();
    expect(UserTwoFactor::query()->count())->toBe(0)
        ->and(UserRecoveryCode::query()->count())->toBe(0)
        ->and(PersonalAccessToken::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'two_factor.disabled')->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', 'api_token.revoked_all')->sole()->metadata)->toBe(['count' => 1, 'reason' => 'two_factor_disabled'])
        ->and(twoFactorNotices($user))->toBe(['disabled']);
    consoleBrowser()->login($user->email)->assertOk();
});

test('there is nothing to disable or regenerate without two-factor authentication', function (): void {
    $browser = signedInBrowser(User::factory()->create());

    $browser->json('DELETE', TWO_FACTOR)->assertConflict()->assertJsonPath('code', 'TWO_FACTOR_NOT_ENABLED');
    $browser->json('POST', TWO_FACTOR.'/recovery-codes')->assertConflict()->assertJsonPath('code', 'TWO_FACTOR_NOT_ENABLED');
    $browser->json('GET', '/api/v1/auth/user')->assertOk();
});

test('with the flag off nobody can enrol', function (): void {
    config(['sakala.two_factor.enabled' => false]);
    $browser = signedInBrowser(User::factory()->create());

    $browser->json('GET', TWO_FACTOR)->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.enabled', false);
    $browser->json('POST', TWO_FACTOR)->assertNotFound();
    $browser->json('POST', TWO_FACTOR.'/confirm', ['code' => '123456'])->assertNotFound();
    $browser->json('POST', TWO_FACTOR.'/recovery-codes')->assertNotFound();
    $browser->json('DELETE', TWO_FACTOR)->assertNotFound();
    $browser->json('POST', '/api/v1/auth/confirm', ['password' => 'password'])->assertNotFound();
});

test('with the flag off an enrolled account can still manage and disable it', function (): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    config(['sakala.two_factor.enabled' => false]);
    $browser = signedInBrowser($user, $secret);

    $browser->json('GET', TWO_FACTOR)->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.enabled', true);
    $browser->json('POST', TWO_FACTOR.'/recovery-codes')->assertOk();
    $browser->json('POST', '/api/v1/auth/confirm', ['code' => totpCode($secret, 1)])->assertOk();
    $browser->json('DELETE', TWO_FACTOR)->assertNoContent();
    consoleBrowser()->login($user->email)->assertOk();
});

test('the data export says since when, only for an enrolled account, and never the secret', function (): void {
    $plain = signedInBrowser(User::factory()->create())->json('GET', '/api/v1/auth/account/export')->assertOk();
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user, ['7K2QM-X9D4T']);
    $export = signedInBrowser($user, $secret)->json('GET', '/api/v1/auth/account/export')->assertOk();

    expect($plain->json('data.account'))->not->toHaveKey('two_factor_enabled_at')
        ->and($export->json('data.account.two_factor_enabled_at'))->toBe(now()->toAtomString())
        ->and($export->getContent())->not->toContain($secret);
});
