<?php

declare(strict_types=1);

use App\Actions\Institution\InstallCampusProfileAction;
use App\Actions\Institution\InviteCampusAccountsAction;
use App\Models\CampusInvitation;
use App\Models\User;
use App\Notifications\Institution\CampusInvitationNotification;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    config([
        'sakala.email_delivery_enabled' => true,
        'sakala.campus_verification.enabled' => true,
        'sakala.campus_verification.email_suffixes' => 'ac.id',
        'sakala.databases.default_max_count' => 0,
        'sakala.databases.default_max_storage_mb' => 0,
    ]);
    Notification::fake();
    app(InstallCampusProfileAction::class)->handle('tes');
});

test('two runs at once invite an account once: the second waits for the record of the first', function (): void {
    $user = User::factory()->create(['email' => 'rani@kampus.ac.id']);
    $action = app(InviteCampusAccountsAction::class);

    $blocked = whileTransactionHoldsLocks(fn () => $action->handle(), fn () => $action->handle());

    expect($blocked->getMessage())->toContain('insert into "campus_invitations"');

    $action->handle();

    Notification::assertSentToTimes($user, CampusInvitationNotification::class, 1);
    expect(CampusInvitation::query()->count())->toBe(1);
});
