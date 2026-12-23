<?php

declare(strict_types=1);

use App\Models\AuditEvent;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Notifications\Account\TwoFactorNotification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    enableTwoFactor();
    Notification::fake();
});

test('the operator resets the only admin, who must enrol again before using admin routes', function (): void {
    $admin = adminApiAdmin(['email' => 'admin@example.test']);
    enrolInTwoFactor($admin, ['7K2QM-X9D4T']);
    issueApiToken($admin);

    $this->artisan('user:reset-two-factor', ['email' => ' Admin@example.test ', '--reason' => 'HP hilang'])
        ->expectsOutputToContain('Removed two-factor authentication from admin@example.test')
        ->assertSuccessful();

    $admin->refresh();
    expect($admin->hasTwoFactorEnabled())->toBeFalse()
        ->and($admin->session_generation)->toBe(1)
        ->and($admin->isAdmin())->toBeFalse()
        ->and(PersonalAccessToken::query()->count())->toBe(0);
    $event = AuditEvent::query()->where('action', 'user.two_factor_reset')->sole();
    expect([$event->actor_type, $event->actor_id, $event->metadata['reason']])->toBe(['system', 'cli', 'HP hilang']);
    $revoked = AuditEvent::query()->where('action', 'api_token.revoked_all')->sole();
    expect([$revoked->actor_type, $revoked->actor_id])->toBe(['system', 'cli']);
    Notification::assertSentTo($admin, TwoFactorNotification::class);
});

test('the command changes nothing without a reason, an account, or a second factor', function (array $arguments, string $message): void {
    enrolInTwoFactor(User::factory()->create(['email' => 'rani@example.test']));
    User::factory()->create(['email' => 'budi@example.test']);

    $this->artisan('user:reset-two-factor', [...$arguments, '--no-interaction' => true])
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(AuditEvent::query()->where('action', 'user.two_factor_reset')->count())->toBe(0)
        ->and(User::query()->where('email', 'rani@example.test')->sole()->hasTwoFactorEnabled())->toBeTrue();
})->with([
    'no reason' => [['email' => 'rani@example.test'], 'needs --reason'],
    'unknown account' => [['email' => 'siapa@example.test', '--reason' => 'tes'], 'No user has the email'],
    'no second factor' => [['email' => 'budi@example.test', '--reason' => 'tes'], 'does not use two-factor'],
]);

test('promoting an account says it has to enrol first, and demoting an admin without a second factor still works', function (): void {
    adminApiAdmin();
    User::factory()->create(['email' => 'rani@example.test']);

    $this->artisan('user:admin', ['email' => 'rani@example.test', '--reason' => 'tes'])
        ->expectsOutputToContain('until they turn on two-factor authentication')
        ->assertSuccessful();
    $this->artisan('user:admin', ['email' => 'rani@example.test', '--reason' => 'tes'])
        ->expectsOutputToContain('already an admin')
        ->assertSuccessful();
    $this->artisan('user:admin', ['email' => 'rani@example.test', '--demote' => true, '--reason' => 'tes'])
        ->expectsOutputToContain('Demoted')
        ->assertSuccessful();
});
