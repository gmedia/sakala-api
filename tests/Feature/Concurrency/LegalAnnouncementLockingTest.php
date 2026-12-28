<?php

declare(strict_types=1);

use App\Actions\Legal\AnnounceLegalChangeAction;
use App\Models\LegalChangeAnnouncement;
use App\Models\User;
use App\Notifications\Legal\LegalDocumentChangedNotification;
use App\Notifications\Legal\LegalDocumentsChangedNotification;
use App\Support\Legal\LegalChangeCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    announcedTogether();
    Notification::fake();
    $this->announce = fn (string ...$versions) => app(AnnounceLegalChangeAction::class)->handle(
        array_map(app(LegalChangeCatalog::class)->find(...), $versions),
        CarbonImmutable::now()->addWeek(),
    );
});

test('a single and a combined announcement at once tell nobody twice and skip nothing', function (): void {
    $user = User::factory()->create();

    $blocked = whileTransactionHoldsLocks(
        fn () => ($this->announce)('privasi-v9'),
        fn () => ($this->announce)('syarat-v8', 'penggunaan-wajar-v8', 'privasi-v9'),
    );

    // It waited for the other run's record, and its own were undone.
    expect($blocked->getMessage())->toContain('insert into "legal_change_announcements"')
        ->and(LegalChangeAnnouncement::query()->pluck('version')->all())->toBe(['privasi-v9']);

    ($this->announce)('syarat-v8', 'penggunaan-wajar-v8', 'privasi-v9');

    Notification::assertSentToTimes($user, LegalDocumentChangedNotification::class, 1);
    Notification::assertSentTo($user, LegalDocumentsChangedNotification::class, fn (LegalDocumentsChangedNotification $mail): bool => array_column($mail->changes, 'version') === ['syarat-v8', 'penggunaan-wajar-v8']);
    Notification::assertCount(2);
});
