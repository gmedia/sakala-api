<?php

declare(strict_types=1);

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;

/* Creating and regenerating a token asks an account with a second factor to confirm (docs/AUTHENTICATION.md#token-api). */

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    enableApiTokens();
    enableTwoFactor();
    Notification::fake();
});

/** @return array<string, mixed> */
function stepUpTokenBody(User $user): array
{
    return ['name' => 'ci', 'workspace_id' => $user->personalWorkspace()->value('id'), 'scopes' => ['projects:read']];
}

test('an account with a second factor confirms before it creates or regenerates a token', function (bool $flag): void {
    $user = User::factory()->create();
    $secret = enrolInTwoFactor($user);
    config(['sakala.two_factor.enabled' => $flag]);
    $tokenId = issueApiToken($user)->token->id;
    $browser = consoleBrowser();
    $browser->login($user->email)->assertStatus(202);
    $browser->json('POST', '/api/v1/auth/two-factor-challenge', ['code' => totpCode($secret)])->assertOk();
    $this->travel(16)->minutes();

    $hash = PersonalAccessToken::query()->sole()->token;
    $create = fn () => $browser->json('POST', '/api/v1/app/api-tokens', stepUpTokenBody($user));
    $regenerate = fn () => $browser->json('POST', "/api/v1/app/api-tokens/{$tokenId}/regenerate");

    foreach ([$create, $regenerate] as $request) {
        $request()->assertForbidden()
            ->assertJsonPath('code', 'REAUTHENTICATION_REQUIRED')
            ->assertJsonPath('methods', ['totp', 'recovery_code']);
    }

    expect(PersonalAccessToken::query()->sole()->token)->toBe($hash);

    $browser->json('POST', '/api/v1/auth/confirm', ['code' => totpCode($secret)])->assertOk();
    $create()->assertCreated();
    $regenerate()->assertOk();

    // Reading and revoking never ask.
    $this->travel(16)->minutes();
    $browser->json('GET', '/api/v1/app/api-tokens')->assertOk();
    $browser->json('DELETE', "/api/v1/app/api-tokens/{$tokenId}")->assertNoContent();
})->with(['flag on' => true, 'flag off' => false]);

test('an account without a second factor is not asked, however old its login', function (bool $flag): void {
    config(['sakala.two_factor.enabled' => $flag]);
    $user = User::factory()->create();
    $browser = consoleBrowser();
    $browser->login($user->email)->assertOk();
    $this->travel(60)->minutes();

    $created = $browser->json('POST', '/api/v1/app/api-tokens', stepUpTokenBody($user))->assertCreated();
    $browser->json('POST', "/api/v1/app/api-tokens/{$created->json('data.token.id')}/regenerate")->assertOk();
})->with(['flag on' => true, 'flag off' => false]);

test('a request already running when the sessions end makes no token', function (Closure $change, bool $regenerate): void {
    $user = User::factory()->create();
    $tokenId = issueApiToken($user)->token->id;
    $hash = PersonalAccessToken::query()->sole()->token;
    $browser = consoleBrowser();
    $browser->login($user->email)->assertOk();
    beforeNextTransaction(static fn () => $change($user));

    $regenerate
        ? $browser->json('POST', "/api/v1/app/api-tokens/{$tokenId}/regenerate")->assertUnauthorized()
        : $browser->json('POST', '/api/v1/app/api-tokens', stepUpTokenBody($user))->assertUnauthorized();
    expect(PersonalAccessToken::query()->sole()->token)->toBe($hash);
})->with([
    'second factor changed' => [static fn (User $user) => User::query()->whereKey($user->id)->increment('session_generation')],
    'password changed' => [static fn (User $user) => User::query()->whereKey($user->id)->update(['password' => bcrypt('lain')])],
])->with(['create' => false, 'regenerate' => true]);
