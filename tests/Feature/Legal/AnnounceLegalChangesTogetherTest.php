<?php

declare(strict_types=1);

use App\Enums\LegalDocument;
use App\Models\LegalChangeAnnouncement;
use App\Models\User;
use App\Notifications\Legal\LegalDocumentChangedNotification;
use App\Notifications\Legal\LegalDocumentsChangedNotification;
use App\Support\Legal\LegalChangeCatalog;
use App\Support\Mail\MailPreviewCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    config()->set('sakala.email_delivery_enabled', true);
    announcedTogether();
    $this->travelTo(CarbonImmutable::parse('2027-02-20 10:00:00', 'Asia/Jakarta'));
    Notification::fake();
});

function announceTogether(array $options = []): PendingCommand
{
    return test()->artisan('legal:announce-change', ['version' => 'privasi-v9', '--with' => ['syarat-v8', 'penggunaan-wajar-v8'], ...$options]);
}

/** @return list<string> */
function announcedVersions(User $user): array
{
    return LegalChangeAnnouncement::query()->where('user_id', $user->id)->orderBy('id')->pluck('version')->all();
}

test('three documents of one date are one email, and one record each', function (): void {
    $users = User::factory()->count(2)->create();
    User::factory()->unverified()->create();

    announceTogether()->assertSuccessful();
    announceTogether()->assertSuccessful();

    Notification::assertCount(2);

    foreach ($users as $user) {
        Notification::assertSentTo($user, LegalDocumentsChangedNotification::class, fn (LegalDocumentsChangedNotification $mail): bool => array_column($mail->changes, 'version') === ['syarat-v8', 'penggunaan-wajar-v8', 'privasi-v9']
            && $mail->effectiveAt->eq(CarbonImmutable::parse('2027-03-01', 'Asia/Jakarta')));
        expect(announcedVersions($user))->toBe(['syarat-v8', 'penggunaan-wajar-v8', 'privasi-v9']);
    }
});

test('an account told about some of them is told about the rest only', function (): void {
    [$none, $one, $two, $all] = User::factory()->count(4)->create();
    $this->artisan('legal:announce-change', ['version' => 'privasi-v9', '--limit' => 0])->assertSuccessful();

    foreach ([[$one, 'privacy_notice', 'privasi-v9'], [$two, 'privacy_notice', 'privasi-v9'], [$two, 'terms', 'syarat-v8'], [$all, 'privacy_notice', 'privasi-v9'], [$all, 'terms', 'syarat-v8'], [$all, 'acceptable_use', 'penggunaan-wajar-v8']] as [$user, $document, $version]) {
        LegalChangeAnnouncement::query()->insert(['user_id' => $user->id, 'document' => $document, 'version' => $version, 'queued_at' => now()]);
    }

    announceTogether(['--dry-run' => true])
        ->expectsTable(['Version', 'Effective', 'Already announced', 'Waiting', 'Would queue'], [['syarat-v8, penggunaan-wajar-v8, privasi-v9', '1 Maret 2027 pukul 00.00 WIB', '1', '3', '3']])
        ->expectsOutputToContain('2 of the waiting accounts already had an email')
        ->assertSuccessful();
    announceTogether()->assertSuccessful();

    Notification::assertCount(3);
    Notification::assertSentTo($none, LegalDocumentsChangedNotification::class, fn (LegalDocumentsChangedNotification $mail): bool => count($mail->changes) === 3);
    Notification::assertSentTo($one, LegalDocumentsChangedNotification::class, fn (LegalDocumentsChangedNotification $mail): bool => array_column($mail->changes, 'version') === ['syarat-v8', 'penggunaan-wajar-v8']);
    Notification::assertSentTo($two, LegalDocumentChangedNotification::class, fn (LegalDocumentChangedNotification $mail): bool => $mail->change->version === 'penggunaan-wajar-v8');
    Notification::assertNotSentTo($all, LegalDocumentsChangedNotification::class);

    // And the single command afterwards has nobody left.
    $this->artisan('legal:announce-change', ['version' => 'syarat-v8'])->assertSuccessful();
    Notification::assertCount(3);
});

test('a run that stops halfway leaves the failed account whole for the next', function (): void {
    $users = User::factory()->count(3)->create();
    $sent = 0;
    $this->instance(Dispatcher::class, Mockery::mock(Dispatcher::class, function ($mock) use (&$sent): void {
        $mock->shouldReceive('send')->andReturnUsing(function () use (&$sent): void {
            if (++$sent === 2) {
                throw new RuntimeException('queue unavailable');
            }
        });
    }));

    expect(fn () => $this->artisan('legal:announce-change', ['version' => 'syarat-v8', '--with' => ['privasi-v9']])->run())->toThrow(RuntimeException::class)
        ->and(LegalChangeAnnouncement::query()->pluck('user_id')->unique()->values()->all())->toBe([$users[0]->id]);

    $this->instance(Dispatcher::class, Notification::fake());
    $this->artisan('legal:announce-change', ['version' => 'syarat-v8', '--with' => ['privasi-v9']])->assertSuccessful();

    Notification::assertNotSentTo($users[0], LegalDocumentsChangedNotification::class);
    Notification::assertSentToTimes($users[1], LegalDocumentsChangedNotification::class, 1);
    Notification::assertSentToTimes($users[2], LegalDocumentsChangedNotification::class, 1);
});

test('the limit counts emails, not documents', function (): void {
    User::factory()->count(3)->create();

    announceTogether(['--limit' => 2])->assertSuccessful();

    Notification::assertCount(2);
    expect(LegalChangeAnnouncement::query()->count())->toBe(6);
});

test('the same version twice is announced as one', function (): void {
    $user = User::factory()->create();

    $this->artisan('legal:announce-change', ['version' => 'privasi-v9', '--with' => ['privasi-v9']])->assertSuccessful();

    Notification::assertSentToTimes($user, LegalDocumentChangedNotification::class, 1);
});

test('nothing is sent when one of them cannot be announced', function (array $with, ?Closure $arrange, string $message): void {
    User::factory()->create();
    $arrange?->__invoke();

    $this->artisan('legal:announce-change', ['version' => 'privasi-v9', '--with' => $with])->expectsOutputToContain($message)->assertFailed();

    Notification::assertNothingSent();
    expect(LegalChangeAnnouncement::query()->exists())->toBeFalse();
})->with([
    'no summary' => [['syarat-v99'], null, 'No summary for syarat-v99'],
    'not the published version' => [['syarat-v8'], fn () => config()->set('sakala.legal.versions.terms', 'syarat-v7'), 'The API publishes syarat-v7'],
    'another date' => [['syarat-v8'], fn () => config()->set('sakala.legal.effective_at.terms', '2027-03-02T00:00:00+07:00'), 'Announce them separately.'],
    'no date' => [['syarat-v8'], fn () => config()->set('sakala.legal.effective_at.terms', null), 'No effective date is configured'],
]);

test('the combined email says what asks for agreement, what does not, and whom to ask', function (): void {
    config()->set('sakala.landing_url', 'https://site.example.test');
    $catalog = app(LegalChangeCatalog::class);
    $user = User::factory()->create();
    $text = function (array $versions) use ($catalog, $user): string {
        $mail = (new LegalDocumentsChangedNotification(array_map($catalog->find(...), $versions), CarbonImmutable::parse('2027-03-01', 'Asia/Jakarta')))->toMail($user);

        return implode("\n", array_map(strval(...), $mail->introLines));
    };

    expect($text(['syarat-v8', 'penggunaan-wajar-v8', 'privasi-v9']))
        ->toContain('Kami memperbarui Syarat Layanan, Kebijakan Penggunaan Wajar, dan Pemberitahuan Privasi. Versi barunya berlaku mulai 1 Maret 2027.')
        ->toContain('Console meminta persetujuanmu untuk Syarat Layanan dan Kebijakan Penggunaan Wajar, cukup sekali untuk semuanya.')
        ->toContain('Pemberitahuan Privasi tidak meminta persetujuan.')
        ->toContain("Yang berubah di Syarat Layanan (syarat-v8, menggantikan syarat-v7):\n- Syarat delapan.\nBaca Syarat Layanan: https://site.example.test/syarat")
        ->toContain('Kalau ada pertanyaan tentang Syarat Layanan dan Kebijakan Penggunaan Wajar, kirim email ke info@sakala.dev.')
        ->toContain('Kalau ada pertanyaan tentang Pemberitahuan Privasi, kirim email ke privacy@sakala.dev.');
    expect($text(['syarat-v8', 'penggunaan-wajar-v8']))->not->toContain('tidak meminta persetujuan')->not->toContain('privacy@');
    expect($text(['syarat-v8', 'privasi-v9']))->toContain('persetujuanmu untuk Syarat Layanan. Selama');
});

test('a single email about the terms asks for agreement and gives the general address', function (LegalDocument $document, string $version, bool $asks, string $address): void {
    $mail = (new LegalDocumentChangedNotification(app(LegalChangeCatalog::class)->find($version), CarbonImmutable::parse('2027-03-01', 'Asia/Jakarta')))->toMail(User::factory()->make());
    $text = implode("\n", array_map(strval(...), [...$mail->introLines, ...$mail->outroLines]));

    expect(str_contains($text, 'Console meminta persetujuanmu lagi'))->toBe($asks)
        ->and(str_contains($text, 'tidak meminta persetujuanmu'))->toBe(! $asks)
        ->and($text)->toContain("kirim email ke {$address}.")
        ->and($document->contactEmail())->toBe($address);
})->with([
    [LegalDocument::Terms, 'syarat-v8', true, 'info@sakala.dev'],
    [LegalDocument::AcceptableUse, 'penggunaan-wajar-v8', true, 'info@sakala.dev'],
    [LegalDocument::PrivacyNotice, 'privasi-v9', false, 'privacy@sakala.dev'],
]);

test('every document is linked in the HTML part and spelled out in the text part', function (): void {
    config()->set('sakala.landing_url', 'https://site.example.test');
    $catalog = app(LegalChangeCatalog::class);
    $mails = app(MailPreviewCatalog::class);
    $mail = (new LegalDocumentsChangedNotification([$catalog->find('syarat-v8'), $catalog->find('penggunaan-wajar-v8')], CarbonImmutable::parse('2027-03-01', 'Asia/Jakarta')))->toMail(User::factory()->make());
    ['html' => $html, 'text' => $text] = $mails->render($mail);

    expect($html)->toMatch('#Baca Kebijakan Penggunaan Wajar: <a href="https://site\.example\.test/penggunaan-wajar"[^>]*>https://site\.example\.test/penggunaan-wajar</a>#')
        ->and($text)->toContain('Baca Kebijakan Penggunaan Wajar: https://site.example.test/penggunaan-wajar')
        // Each link ends its own paragraph, so the next document starts a new one.
        ->and(substr_count($html, 'https://site.example.test/syarat</a></p>'))->toBe(1)
        ->and(substr_count($html, 'https://site.example.test/penggunaan-wajar</a></p>'))->toBe(1)
        ->and($text)->toContain("https://site.example.test/syarat\n\nYang berubah di Kebijakan Penggunaan Wajar")
        ->and($text)->toContain("https://site.example.test/penggunaan-wajar\n\n")
        ->and($text)->not->toContain('<')
        ->and($text)->not->toContain('](');
});
