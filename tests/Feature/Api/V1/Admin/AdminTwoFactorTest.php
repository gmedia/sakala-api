<?php

declare(strict_types=1);

use App\Enums\TwoFactorNotice;
use App\Enums\UserRole;
use App\Models\AuditEvent;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\User;
use App\Models\UserRecoveryCode;
use App\Models\UserTwoFactor;
use App\Notifications\Account\TwoFactorNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Tests\Support\ConsoleBrowser;

/* Two-factor authentication required of admins, and the admin reset (docs/AUTHENTICATION.md#wajib-untuk-admin). */

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    enableTwoFactor();
    Notification::fake();
});

/** @return array{0: User, 1: string, 2: ConsoleBrowser} an enrolled admin, the secret, and a session that passed the challenge */
function signedInAdmin(): array
{
    $admin = adminApiAdmin();
    $secret = enrolInTwoFactor($admin);
    $browser = consoleBrowser();
    $browser->login($admin->email)->assertStatus(202);
    $browser->json('POST', '/api/v1/auth/two-factor-challenge', ['code' => totpCode($secret)])->assertOk();

    return [$admin, $secret, $browser];
}

function resetUri(User $user): string
{
    return "/api/v1/admin/users/{$user->id}/two-factor/reset";
}

/** @return list<array{0: string, 1: string}> every route only an admin may use, with IDs that do not exist */
function adminOnlyRoutes(): array
{
    return collect(RouteFacade::getRoutes()->getRoutes())
        ->filter(static fn (Route $route): bool => Str::startsWith($route->uri(), ['api/v1/admin', 'api/agent/v1/agents']))
        ->map(static fn (Route $route): array => [
            $route->methods()[0],
            '/'.preg_replace('/\{\w+\}/', (string) Str::uuid7(), str_replace('{user}', '999999', $route->uri())),
        ])
        ->values()
        ->all();
}

test('while admins must have a second factor, every admin route refuses one without it', function (): void {
    config(['sakala.rate_limits.api' => 1000, 'sakala.custom_domains.enabled' => true, 'sakala.campus_verification.enabled' => true]);
    $this->actingAs(adminApiAdmin(), 'web');
    $routes = adminOnlyRoutes();

    expect(count($routes))->toBeGreaterThan(55);

    foreach ($routes as [$method, $uri]) {
        $this->json($method, $uri, ['reason' => 'tes'])
            ->assertForbidden()
            ->assertJsonPath('code', 'TWO_FACTOR_REQUIRED_FOR_ADMIN');
    }
});

test('someone who is not an admin gets the plain refusal', function (): void {
    $response = $this->actingAs(User::factory()->create(), 'web')->getJson('/api/v1/admin/overview')->assertForbidden();

    expect($response->json('code'))->toBeNull();
});

test('an admin without a second factor has no admin powers outside the admin routes either', function (): void {
    $admin = adminApiAdmin();
    $project = Project::factory()->create();

    $this->actingAs($admin, 'web')->getJson("/api/v1/app/projects/{$project->id}")->assertForbidden();
    $this->getJson('/api/v1/app/projects')->assertOk()->assertJsonCount(0, 'data');

    enrolInTwoFactor($admin);
    $this->getJson("/api/v1/app/projects/{$project->id}")->assertOk();
});

test('with the flag off an admin works as before', function (): void {
    config(['sakala.two_factor.enabled' => false]);

    $this->actingAs(adminApiAdmin(), 'web')->getJson('/api/v1/admin/overview')->assertOk();
    $this->getJson('/api/v1/auth/two-factor')->assertOk()->assertJsonPath('data.required', false);
});

test('the only admin enrols on the session they have and gets the admin routes back', function (): void {
    $admin = adminApiAdmin();
    $browser = consoleBrowser();
    $browser->login($admin->email)->assertOk();
    $this->travel(16)->minutes();

    $browser->json('GET', '/api/v1/admin/overview')->assertForbidden()->assertJsonPath('code', 'TWO_FACTOR_REQUIRED_FOR_ADMIN');
    $browser->json('GET', '/api/v1/auth/user')->assertOk();
    $browser->json('GET', '/api/v1/auth/two-factor')->assertOk()->assertJsonPath('data.required', true)->assertJsonPath('data.enabled', false);
    $browser->json('POST', '/api/v1/auth/confirm', ['password' => 'password'])->assertOk();
    $secret = $browser->json('POST', '/api/v1/auth/two-factor')->assertOk()->json('data.secret');
    $browser->json('GET', '/api/v1/admin/overview')->assertForbidden();
    $browser->json('POST', '/api/v1/auth/two-factor/confirm', ['code' => totpCode($secret)])->assertOk();
    $browser->json('GET', '/api/v1/admin/overview')->assertOk();
    $browser->json('POST', '/api/v1/auth/logout')->assertNoContent();
});

test('an admin without a second factor can still sign out', function (): void {
    $browser = consoleBrowser();
    $browser->login(adminApiAdmin()->email)->assertOk();

    $browser->json('POST', '/api/v1/auth/logout')->assertNoContent();
    $browser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
});

test('an admin cannot turn it off while it is required, also when the promotion lands during the request', function (bool $promotedMeanwhile): void {
    $user = User::factory()->create(['role' => $promotedMeanwhile ? UserRole::User : UserRole::Admin]);
    $secret = enrolInTwoFactor($user);
    $browser = consoleBrowser();
    $browser->login($user->email)->assertStatus(202);
    $browser->json('POST', '/api/v1/auth/two-factor-challenge', ['code' => totpCode($secret)])->assertOk();

    if ($promotedMeanwhile) {
        beforeNextTransaction(static fn () => User::query()->whereKey($user->id)->update(['role' => UserRole::Admin]));
    }

    $browser->json('DELETE', '/api/v1/auth/two-factor')->assertConflict()->assertJsonPath('code', 'TWO_FACTOR_DISABLE_REFUSED');
    expect($user->hasTwoFactorEnabled())->toBeTrue();

    config(['sakala.two_factor.enabled' => false]);
    $browser->json('DELETE', '/api/v1/auth/two-factor')->assertNoContent();
})->with(['admin' => false, 'promoted meanwhile' => true]);

test('a reset removes the factor, every session, and every API token, and tells the owner', function (): void {
    [$admin, , $adminBrowser] = signedInAdmin();
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user, ['7K2QM-X9D4T']);
    $userBrowser = consoleBrowser();
    $userBrowser->login($user->email)->assertStatus(202);
    $userBrowser->json('POST', '/api/v1/auth/two-factor-challenge', ['code' => totpCode($secret)])->assertOk();
    issueApiToken($user);
    issueApiToken($admin);

    $adminBrowser->json('POST', resetUri($user), ['reason' => 'HP hilang, permintaan dari email akun'])
        ->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.two_factor_enabled', false)
        ->assertJsonPath('data.two_factor_enabled_at', null);

    expect(UserTwoFactor::query()->pluck('user_id')->all())->toBe([$admin->id])
        ->and(UserRecoveryCode::query()->whereBelongsTo($user)->count())->toBe(0)
        ->and(PersonalAccessToken::query()->pluck('tokenable_id')->all())->toBe([$admin->id]);
    $userBrowser->json('GET', '/api/v1/auth/user')->assertUnauthorized();
    $adminBrowser->json('GET', '/api/v1/admin/overview')->assertOk();
    consoleBrowser()->login($user->email)->assertOk();

    $event = AuditEvent::query()->where('action', 'user.two_factor_reset')->sole();
    expect($event->actor_id)->toBe((string) $admin->id)
        ->and($event->subject_id)->toBe((string) $user->id)
        ->and($event->ip_address)->toBe('127.0.0.1')
        ->and($event->metadata)->toBe(['reason' => 'HP hilang, permintaan dari email akun']);
    $revoked = AuditEvent::query()->where('action', 'api_token.revoked_all')->sole();
    expect($revoked->actor_id)->toBe((string) $admin->id)
        ->and($revoked->subject_id)->toBe((string) $user->id)
        ->and($revoked->metadata)->toBe(['count' => 1, 'reason' => 'two_factor_reset'])
        ->and(AuditEvent::query()->get()->toJson())->not->toContain($secret);

    Notification::assertSentTo($user, TwoFactorNotification::class, static fn (TwoFactorNotification $sent): bool => $sent->notice === TwoFactorNotice::ResetByAdmin);
    config(['sakala.email_delivery_enabled' => true]);
    expect((new TwoFactorNotification(TwoFactorNotice::ResetByAdmin))->via($user))->toBe(['database', 'broadcast', 'mail']);
});

test('a reset works with the flag off, after the admin confirms their password', function (): void {
    config(['sakala.two_factor.enabled' => false]);
    $admin = adminApiAdmin();
    $user = User::factory()->create();
    enrolInTwoFactor($user);
    $browser = consoleBrowser();
    $browser->login($admin->email)->assertOk();
    $this->travel(16)->minutes();

    $browser->json('POST', resetUri($user), ['reason' => 'tes'])->assertForbidden()->assertJsonPath('methods', ['password']);
    $browser->json('POST', '/api/v1/auth/confirm', ['password' => 'password'])->assertOk();
    $browser->json('POST', resetUri($user), ['reason' => 'tes'])->assertOk();
    expect($user->hasTwoFactorEnabled())->toBeFalse();
});

test('a reset needs the admin to confirm with their own second factor', function (): void {
    [, $secret, $browser] = signedInAdmin();
    $user = User::factory()->create();
    enrolInTwoFactor($user);
    $this->travel(16)->minutes();

    $browser->json('POST', resetUri($user), ['reason' => 'tes'])
        ->assertForbidden()
        ->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED')
        ->assertJsonPath('methods', ['totp', 'recovery_code']);
    $browser->json('POST', '/api/v1/auth/confirm', ['password' => 'password'])->assertForbidden();
    expect($user->hasTwoFactorEnabled())->toBeTrue();

    $browser->json('POST', '/api/v1/auth/confirm', ['code' => totpCode($secret)])->assertOk();
    $browser->json('POST', resetUri($user), ['reason' => 'tes'])->assertOk();
});

test('changing a role needs the same confirmation, so it is no way around it', function (): void {
    [, $secret, $browser] = signedInAdmin();
    $user = User::factory()->create();
    $this->travel(16)->minutes();
    $promote = fn () => $browser->json('PATCH', "/api/v1/admin/users/{$user->id}/role", ['role' => 'admin', 'reason' => 'tes']);

    $promote()->assertForbidden()->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED');
    expect($user->refresh()->role)->toBe(UserRole::User);
    $browser->json('POST', '/api/v1/auth/confirm', ['code' => totpCode($secret)])->assertOk();
    $promote()->assertOk();
});

test('an admin without a second factor changes roles as before while the flag is off', function (): void {
    config(['sakala.two_factor.enabled' => false]);
    $browser = consoleBrowser();
    $browser->login(adminApiAdmin()->email)->assertOk();
    $this->travel(60)->minutes();

    $browser->json('PATCH', '/api/v1/admin/users/'.User::factory()->create()->id.'/role', ['role' => 'admin', 'reason' => 'tes'])->assertOk();
});

test('a reset needs a reason', function (mixed $reason): void {
    [, , $browser] = signedInAdmin();
    $user = User::factory()->create();
    enrolInTwoFactor($user);

    $browser->json('POST', resetUri($user), ['reason' => $reason])->assertUnprocessable()->assertJsonValidationErrors('reason');
    expect($user->hasTwoFactorEnabled())->toBeTrue();
})->with([null, '   ', fn (): string => str_repeat('a', 501)]);

test('a reset refuses the own account, another admin, and an account without a second factor', function (): void {
    [$admin, , $browser] = signedInAdmin();
    $otherAdmin = adminApiAdmin();
    enrolInTwoFactor($otherAdmin);
    $plain = User::factory()->create();

    $browser->json('POST', resetUri($admin), ['reason' => 'tes'])->assertConflict()->assertJsonPath('code', 'TWO_FACTOR_SELF_RESET');
    $browser->json('POST', resetUri($otherAdmin), ['reason' => 'tes'])->assertConflict()->assertJsonPath('code', 'TWO_FACTOR_RESET_TARGET_IS_ADMIN');
    $browser->json('POST', resetUri($plain), ['reason' => 'tes'])->assertConflict()->assertJsonPath('code', 'TWO_FACTOR_NOT_ENABLED');
    expect(UserTwoFactor::query()->count())->toBe(2);

    // The way for another admin: the role goes first.
    $browser->json('PATCH', "/api/v1/admin/users/{$otherAdmin->id}/role", ['role' => 'user', 'reason' => 'tes'])->assertOk();
    $browser->json('POST', resetUri($otherAdmin), ['reason' => 'tes'])->assertOk();
});

test('a reset is stopped when the admin lost the session or the role while it was running', function (Closure $change, int $status): void {
    [$admin, , $browser] = signedInAdmin();
    $user = User::factory()->create();
    enrolInTwoFactor($user);
    beforeNextTransaction(static fn () => $change($admin));

    $browser->json('POST', resetUri($user), ['reason' => 'tes'])->assertStatus($status);
    expect($user->hasTwoFactorEnabled())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'user.two_factor_reset')->count())->toBe(0);
})->with([
    'password reset' => [static fn (User $admin) => User::query()->whereKey($admin->id)->update(['password' => bcrypt('lain')]), 401],
    'sessions ended' => [static fn (User $admin) => User::query()->whereKey($admin->id)->increment('session_generation'), 401],
    'demoted' => [static fn (User $admin) => User::query()->whereKey($admin->id)->update(['role' => UserRole::User]), 403],
]);

test('after a reset, wrong codes from before do not lock the owner out of the new factor', function (): void {
    config(['sakala.rate_limits.two_factor_failures' => 1]);
    [, , $browser] = signedInAdmin();
    $user = User::factory()->create();
    $old = enrolInTwoFactor($user);
    $owner = consoleBrowser();
    $owner->login($user->email)->assertStatus(202);
    $owner->json('POST', '/api/v1/auth/two-factor-challenge', ['code' => wrongTotpCode($old)])->assertUnprocessable();
    $owner->json('POST', '/api/v1/auth/two-factor-challenge', ['code' => wrongTotpCode($old)])->assertTooManyRequests();

    $browser->json('POST', resetUri($user), ['reason' => 'tes'])->assertOk();
    $secret = enrolInTwoFactor($user);
    $owner->login($user->email)->assertStatus(202);
    $owner->json('POST', '/api/v1/auth/two-factor-challenge', ['code' => totpCode($secret)])->assertOk();
});

test('admins see whether an account uses it and since when, and nothing more', function (): void {
    [$admin, , $browser] = signedInAdmin();
    $enrolled = User::factory()->create();
    $secret = enrolInTwoFactor($enrolled);
    $waiting = User::factory()->create();
    UserTwoFactor::query()->create(['user_id' => $waiting->id, 'secret' => 'JBSWY3DPEHPK3PXP', 'pending_expires_at' => now()->addMinutes(5)]);
    $since = $enrolled->twoFactor()->sole()->confirmed_at->toAtomString();

    DB::enableQueryLog();
    $list = $browser->json('GET', '/api/v1/admin/users')->assertOk();
    // One for the whole page, however many accounts it has.
    expect(collect(DB::getQueryLog())->filter(static fn (array $query): bool => str_contains($query['query'], '"user_two_factor"."user_id" in ('))->count())->toBe(1);
    expect(collect($list->json('data'))->mapWithKeys(static fn (array $row): array => [$row['id'] => [$row['two_factor_enabled'], $row['two_factor_enabled_at']]])->all())
        ->toEqual([
            $admin->id => [true, $admin->twoFactor()->sole()->confirmed_at->toAtomString()],
            $enrolled->id => [true, $since],
            $waiting->id => [false, null],
        ]);
    $detail = $browser->json('GET', "/api/v1/admin/users/{$enrolled->id}")->assertOk()
        ->assertJsonPath('data.user.two_factor_enabled', true)
        ->assertJsonPath('data.user.two_factor_enabled_at', $since);

    expect($list->content().$detail->content())->not->toContain($secret)->not->toContain('recovery')->not->toContain('last_used_step');
});
