<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.email_link_confirmation_enabled' => true]);
    Notification::fake();
});

function emailedVerificationLink(User $user, int $minutes = 60): string
{
    return URL::temporarySignedRoute('verification.verify', now()->addMinutes($minutes), ['user' => $user->id, 'hash' => sha1($user->email)]);
}

function emailedChangeLink(User $user, string $email): string
{
    return URL::temporarySignedRoute('email-change.confirm', now()->addHour(), ['user' => $user->id, 'hash' => sha1($email)]);
}

/** Opens an emailed link and returns the query the Console page is opened with. */
function openedPageQuery(object $test, string $link, string $page): string
{
    $location = (string) $test->get($link)->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith(config('sakala.console_url').$page.'?');

    return (string) parse_url($location, PHP_URL_QUERY);
}

function pressEmailButton(object $test, string $what, string $query): TestResponse
{
    return $test->postJson("/api/v1/public/email/{$what}?{$query}");
}

test('opening the verification link any number of times verifies nothing; the button does', function (): void {
    $user = User::factory()->unverified()->create();
    Event::fake([Verified::class]);
    $link = emailedVerificationLink($user);

    $this->head($link)->assertRedirect();
    $this->get($link)->assertRedirect();
    $query = openedPageQuery($this, $link, '/verify-email');

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
    parse_str($query, $parameters);
    expect(array_keys($parameters))->toBe(['expires', 'hash', 'user', 'signature']);
    parse_str((string) parse_url($link, PHP_URL_QUERY), $emailed);
    expect($parameters['expires'])->toBe($emailed['expires']);

    pressEmailButton($this, 'verify', $query)
        ->assertOk()
        ->assertExactJson(['data' => ['email_verified' => true, 'campus_verification' => null]]);

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->assertGuest('web');

    // A second press, and the link opened again, answer the same and do nothing.
    pressEmailButton($this, 'verify', $query)->assertOk();
    $this->get($link)->assertRedirect(config('sakala.console_url').'/email-verified?status=success');
    Event::assertDispatchedTimes(Verified::class, 1);
});

test('the button needs no session, cookie, or CSRF token, from any host the API has', function (): void {
    $user = User::factory()->unverified()->create();
    $query = openedPageQuery($this, emailedVerificationLink($user), '/verify-email');

    $response = $this->post("http://api.lain.test/api/v1/public/email/verify?{$query}", [], ['Accept' => 'application/json', 'Origin' => config('sakala.console_url')]);

    $response->assertOk();
    expect($response->headers->getCookies())->toBe([]);
});

test('a link that is altered, expired, or for another address changes nothing', function (Closure $alter): void {
    $user = User::factory()->unverified()->create();
    $query = openedPageQuery($this, emailedVerificationLink($user), '/verify-email');

    pressEmailButton($this, 'verify', $alter($this, $user, $query))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'EMAIL_LINK_INVALID');

    expect($user->fresh()?->hasVerifiedEmail() ?? false)->toBeFalse();
})->with([
    'no query' => [fn () => ''],
    'added parameter' => [fn ($test, User $user, string $query) => $query.'&campus=1'],
    'another account' => [fn ($test, User $user, string $query) => str_replace("user={$user->id}", 'user='.User::factory()->unverified()->create()->id, $query)],
    'the query of the emailed link itself' => [fn ($test, User $user) => 'user='.$user->id.'&hash='.sha1($user->email).'&'.parse_url(emailedVerificationLink($user), PHP_URL_QUERY)],
    'a change link used to verify' => [function ($test, User $user): string {
        $user->update(['pending_email' => $user->email]);

        return openedPageQuery($test, emailedChangeLink($user, $user->email), '/confirm-email-change');
    }],
    'expired with the emailed link' => [function ($test, User $user, string $query): string {
        $test->travel(61)->minutes();

        return $query;
    }],
    'the address changed' => [function ($test, User $user, string $query): string {
        $user->update(['email' => 'lain@example.test']);

        return $query;
    }],
    'the account is gone' => [function ($test, User $user, string $query): string {
        Workspace::query()->where('personal_user_id', $user->id)->delete();
        $user->delete();

        return $query;
    }],
]);

test('an emailed link that is altered, expired, or stale leads to the error page', function (): void {
    $user = User::factory()->unverified()->create();
    $error = config('sakala.console_url').'/email-verified?status=error';

    $this->get(emailedVerificationLink($user).'&tampered=1')->assertRedirect($error);
    $this->get(emailedVerificationLink($user, -1))->assertRedirect($error);
    $link = emailedVerificationLink($user);
    $user->update(['email' => 'lain@example.test']);
    $this->get($link)->assertRedirect($error);
});

test('a password reset before the button leaves nothing to do for it', function (): void {
    $user = User::factory()->unverified()->create();
    $query = openedPageQuery($this, emailedVerificationLink($user), '/verify-email');
    $user->forceFill(['email_verified_at' => now()->subMinute()])->save();
    $at = $user->fresh()->email_verified_at;

    pressEmailButton($this, 'verify', $query)->assertOk();

    expect($user->fresh()->email_verified_at?->equalTo($at))->toBeTrue();
});

test('opening the email change link changes nothing; the button does, once', function (): void {
    $user = User::factory()->create(['email' => 'lama@example.test', 'pending_email' => 'baru@example.test']);
    $link = emailedChangeLink($user, 'baru@example.test');
    $query = openedPageQuery($this, $link, '/confirm-email-change');

    expect($user->fresh()->email)->toBe('lama@example.test');

    pressEmailButton($this, 'change', $query)->assertOk()->assertExactJson(['data' => ['email_changed' => true]]);
    pressEmailButton($this, 'change', $query)->assertOk();

    expect($user->fresh()->email)->toBe('baru@example.test')
        ->and($user->notifications()->count() <= 1)->toBeTrue();
    $this->get($link)->assertRedirect(config('sakala.console_url').'/email-changed?status=error');
});

test('a newer email change request makes the opened page of an older one useless', function (): void {
    $user = User::factory()->create(['email' => 'lama@example.test', 'pending_email' => 'satu@example.test']);
    $query = openedPageQuery($this, emailedChangeLink($user, 'satu@example.test'), '/confirm-email-change');
    $user->update(['pending_email' => 'dua@example.test']);

    pressEmailButton($this, 'change', $query)->assertUnprocessable()->assertJsonPath('code', 'EMAIL_LINK_INVALID');

    expect($user->fresh()->email)->toBe('lama@example.test');
});

test('an address another account took meanwhile is not applied', function (): void {
    $user = User::factory()->create(['email' => 'lama@example.test', 'pending_email' => 'baru@example.test']);
    $query = openedPageQuery($this, emailedChangeLink($user, 'baru@example.test'), '/confirm-email-change');
    User::factory()->create(['email' => 'baru@example.test']);

    pressEmailButton($this, 'change', $query)->assertUnprocessable()->assertJsonPath('code', 'EMAIL_LINK_INVALID');
});

test('with the switch off a link applies at once, and a page opened before still works', function (): void {
    $user = User::factory()->unverified()->create();
    $query = openedPageQuery($this, emailedVerificationLink($user), '/verify-email');
    config(['sakala.email_link_confirmation_enabled' => false]);

    pressEmailButton($this, 'verify', $query)->assertOk();

    $other = User::factory()->unverified()->create();
    $this->get(emailedVerificationLink($other))->assertRedirect(config('sakala.console_url').'/email-verified?status=success');
    expect($other->fresh()->hasVerifiedEmail())->toBeTrue();
});
