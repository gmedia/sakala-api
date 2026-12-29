<?php

declare(strict_types=1);

use App\Actions\Auth\DeleteAccountAction;
use App\Actions\Institution\InstallCampusProfileAction;
use App\Actions\Institution\InviteCampusAccountsAction;
use App\Actions\Institution\RequestCampusVerificationAction;
use App\Actions\Workspace\CreatePersonalWorkspaceAction;
use App\Enums\InstitutionVerificationStatus;
use App\Enums\LimitProfileSource;
use App\Enums\ProjectStatus;
use App\Models\CampusInvitation;
use App\Models\InstitutionDomain;
use App\Models\InstitutionVerification;
use App\Models\LimitProfile;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Institution\CampusInvitationNotification;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\PendingCommand;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'mail.default' => 'array',
        'sakala.email_delivery_enabled' => true,
        'sakala.campus_verification.enabled' => true,
        'sakala.campus_verification.email_suffixes' => 'ac.id',
        'sakala.campus_verification.max_active' => 20,
        'sakala.databases.default_max_count' => 0,
        'sakala.databases.default_max_storage_mb' => 0,
        'sakala.legal.versions.privacy_notice' => 'privasi-v6',
        'sakala.legal.effective_at.privacy_notice' => '2027-01-05T00:00:00+07:00',
        'sakala.legal.previous_versions.privacy_notice' => 'privasi-v5',
    ]);
    app(InstallCampusProfileAction::class)->handle('tes');
    $this->travelTo(CarbonImmutable::parse('2027-01-05 09:00:00', 'Asia/Jakarta'));
});

/** @param  array<string, mixed>  $options */
function inviteCampus(array $options = []): PendingCommand
{
    return test()->artisan('institutions:invite-campus-accounts', $options);
}

function invitedMailCount(): int
{
    return count(Mail::mailer('array')->getSymfonyTransport()->messages());
}

function campusInvitePersonal(User $user): Workspace
{
    return app(CreatePersonalWorkspaceAction::class)->handle($user);
}

test('an account with a verified campus address gets one email, whatever is run again', function (): void {
    User::factory()->create(['email' => 'rani@mhs.kampus.ac.id']);

    inviteCampus()->expectsOutputToContain('Queued 1 emails')->assertSuccessful();
    inviteCampus()->assertSuccessful();

    expect(invitedMailCount())->toBe(1);
    $email = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();

    expect($email->getTo()[0]->getAddress())->toBe('rani@mhs.kampus.ac.id')
        ->and($email->getTextBody())->toContain('1 database terkelola dengan total penyimpanan 256 MB')
        ->toContain(config('sakala.console_url').'/settings?tab=campus')
        ->toContain('kirim email ke privacy@sakala.dev')
        ->and(CampusInvitation::query()->sole()->sent_at?->equalTo(now()))->toBeTrue()
        ->and(InstitutionVerification::query()->exists())->toBeFalse();
});

test('a dry run prints counts, no address, and queues nothing', function (): void {
    Notification::fake();
    User::factory()->create(['email' => 'rani@kampus.ac.id']);
    User::factory()->create(['email' => 'budi@kampus.ac.id']);
    User::factory()->create(['email' => 'orang@example.test']);

    inviteCampus(['--dry-run' => true])
        ->expectsTable(['Already invited', 'Not sent yet', 'Objected', 'Waiting', 'Would queue', 'Places left'], [['0', '0', '0', '2', '2', '20']])
        ->doesntExpectOutputToContain('kampus.ac.id')
        ->assertSuccessful();

    Notification::assertNothingSent();
    expect(CampusInvitation::query()->exists())->toBeFalse();
});

test('nobody outside the notice is invited', function (Closure $given): void {
    Notification::fake();
    $user = User::factory()->create(['email' => 'rani@kampus.ac.id']);
    $given($user);

    inviteCampus()->run();

    Notification::assertNothingSent();
    expect(CampusInvitation::query()->whereNotNull('sent_at')->exists())->toBeFalse();
})->with([
    'unverified' => [fn (User $user) => $user->forceFill(['email_verified_at' => null])->save()],
    'not a campus address' => [fn (User $user) => $user->update(['email' => 'rani@example.test'])],
    'accepted here, but not under .ac.id' => [function (User $user): void {
        config(['sakala.campus_verification.email_suffixes' => 'ac.id,sch.id']);
        $user->update(['email' => 'rani@smk.sch.id']);
    }],
    'the bare suffix' => [fn (User $user) => $user->update(['email' => 'rani@ac.id'])],
    'blocked institution' => [fn (User $user) => InstitutionDomain::query()->create(['domain' => 'kampus.ac.id', 'blocked_at' => now()])],
    'pending claim' => [fn (User $user) => InstitutionVerification::factory()->create(['user_id' => $user->id, 'status' => InstitutionVerificationStatus::Pending])],
    'verified claim' => [fn (User $user) => InstitutionVerification::factory()->create(['user_id' => $user->id])],
    'expired claim' => [fn (User $user) => InstitutionVerification::factory()->create(['user_id' => $user->id, 'status' => InstitutionVerificationStatus::Expired, 'email' => null, 'canonical_email' => null])],
    'revoked claim' => [fn (User $user) => InstitutionVerification::factory()->create(['user_id' => $user->id, 'status' => InstitutionVerificationStatus::Revoked, 'email' => null, 'canonical_email' => null])],
    'the mailbox verified on another account' => [fn (User $user) => InstitutionVerification::factory()->create(['email' => 'rani@kampus.ac.id', 'canonical_email' => 'rani@kampus.ac.id'])],
    'an admin profile' => [fn (User $user) => campusInvitePersonal($user)->update(['limit_profile_id' => LimitProfile::factory()->create()->id, 'limit_profile_source' => LimitProfileSource::Admin])],
    'a suspended project' => [fn (User $user) => Project::factory()->create(['user_id' => $user->id, 'workspace_id' => campusInvitePersonal($user)->id, 'status' => ProjectStatus::Suspended])],
    'feature off' => [fn (User $user) => config(['sakala.campus_verification.enabled' => false])],
    'email off' => [fn (User $user) => config(['sakala.email_delivery_enabled' => false])],
    'no profile installed' => [fn (User $user) => LimitProfile::query()->whereNotNull('automatic_grant')->delete()],
    'a profile that lowers another limit' => [fn (User $user) => config(['sakala.valkey.default_max_count' => 1, 'sakala.valkey.default_max_memory_mb' => 64])],
    'no place left' => [fn (User $user) => config(['sakala.campus_verification.max_active' => 0])],
]);

test('an account whose code was never typed is invited once the sweep deleted its claim', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email' => 'rani@kampus.ac.id']);
    app(RequestCampusVerificationAction::class)->handle($user, 'rani@kampus.ac.id');

    inviteCampus()->assertSuccessful();
    Notification::assertNotSentTo($user, CampusInvitationNotification::class);

    $this->travel(2)->days();
    $this->artisan('institutions:sweep-verifications')->assertSuccessful();
    inviteCampus()->assertSuccessful();
    Notification::assertSentToTimes($user, CampusInvitationNotification::class, 1);
});

test('sending is refused until privasi-v6 is in force, and a dry run says so', function (string $at, array $legal): void {
    Notification::fake();
    User::factory()->create(['email' => 'rani@kampus.ac.id']);
    config($legal);
    $this->travelTo(CarbonImmutable::parse($at, 'Asia/Jakarta'));

    inviteCampus()->expectsOutputToContain('does not name this email')->assertFailed();
    inviteCampus(['--dry-run' => true])->expectsOutputToContain('this is refused now')->assertSuccessful();

    Notification::assertNothingSent();
    expect(CampusInvitation::query()->exists())->toBeFalse();
})->with([
    'one second early' => ['2027-01-04 23:59:59', []],
    'early, although a notice without a date is configured' => ['2027-01-04 23:59:59', ['sakala.legal.effective_at.privacy_notice' => '']],
    'postponed' => ['2027-01-06 09:00:00', ['sakala.legal.effective_at.privacy_notice' => '2027-01-12T00:00:00+07:00']],
    'an API that still ships privasi-v5' => ['2027-01-06 09:00:00', ['sakala.legal.versions.privacy_notice' => 'privasi-v5', 'sakala.legal.effective_at.privacy_notice' => '2026-12-29T00:00:00+07:00', 'sakala.legal.previous_versions.privacy_notice' => 'privasi-v4']],
]);

test('sending is allowed from the first second of 5 January 2027 WIB', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-05 00:00:00', 'Asia/Jakarta'));
    User::factory()->create(['email' => 'rani@kampus.ac.id']);

    inviteCampus()->assertSuccessful();

    expect(invitedMailCount())->toBe(1);
});

test('an account that objected before the date never gets the email', function (): void {
    $user = User::factory()->create(['email' => 'rani@kampus.ac.id']);
    $this->travelTo(CarbonImmutable::parse('2026-12-30 09:00:00', 'Asia/Jakarta'));
    inviteCampus(['--leave-out' => [(string) $user->id]])->expectsOutputToContain("Account {$user->id} is left out.")->assertSuccessful();
    inviteCampus(['--leave-out' => ['999999']])->assertFailed();

    $this->travelTo(CarbonImmutable::parse('2027-01-05 09:00:00', 'Asia/Jakarta'));
    inviteCampus()
        ->expectsTable(['Already invited', 'Not sent yet', 'Objected', 'Waiting', 'Queued', 'Places left'], [['0', '0', '1', '0', '0', '20']])
        ->assertSuccessful();

    expect(invitedMailCount())->toBe(0);
});

test('an email still in the queue is held back after an objection or a verification', function (Closure $meanwhile): void {
    Queue::fake();
    $user = User::factory()->create(['email' => 'rani@kampus.ac.id']);
    inviteCampus()->assertSuccessful();

    $meanwhile($user);
    Queue::pushed(SendQueuedNotifications::class)->sole()->handle(app(ChannelManager::class));

    expect(invitedMailCount())->toBe(0)
        ->and(CampusInvitation::query()->whereNotNull('sent_at')->exists())->toBeFalse();

    inviteCampus()->assertSuccessful();
    Queue::assertPushed(SendQueuedNotifications::class, 1);
})->with([
    'objection' => [fn (User $user) => inviteCampus(['--leave-out' => [(string) $user->id]])->run()],
    'verification' => [fn (User $user) => InstitutionVerification::factory()->create(['user_id' => $user->id])],
]);

test('an email that failed after the mail server took it is not sent again by queue:retry', function (): void {
    Queue::fake();
    $user = User::factory()->create(['email' => 'rani@kampus.ac.id']);
    inviteCampus()->assertSuccessful();
    $job = Queue::pushed(SendQueuedNotifications::class)->sole();

    expect($job->tries)->toBe(1)
        ->and(CampusInvitation::query()->sole()->sent_at)->toBeNull();

    // The same payload twice is what queue:retry does to a job whose worker died after the send.
    $job->handle(app(ChannelManager::class));
    $sentAt = CampusInvitation::query()->sole()->sent_at;
    $this->travel(1)->hours();
    $job->handle(app(ChannelManager::class));

    // Also when the account verified in between: the record of the sent email stays.
    InstitutionVerification::factory()->create(['user_id' => $user->id]);
    $job->handle(app(ChannelManager::class));

    expect(invitedMailCount())->toBe(1)
        ->and($sentAt)->not->toBeNull()
        ->and(CampusInvitation::query()->sole()->sent_at?->equalTo($sentAt))->toBeTrue();
});

test('an account held back because the limit filled up is invited by a later run', function (): void {
    Queue::fake();
    User::factory()->create(['email' => 'rani@kampus.ac.id']);
    inviteCampus()->assertSuccessful();
    config(['sakala.campus_verification.max_active' => 0]);
    Queue::pushed(SendQueuedNotifications::class)->sole()->handle(app(ChannelManager::class));

    expect(invitedMailCount())->toBe(0);

    config(['sakala.campus_verification.max_active' => 20]);
    inviteCampus()
        ->expectsTable(['Already invited', 'Not sent yet', 'Objected', 'Waiting', 'Queued', 'Places left'], [['0', '0', '0', '1', '1', '20']])
        ->assertSuccessful();
});

test('a run that dies between the record and the queue loses the email instead of repeating it', function (): void {
    $user = User::factory()->create(['email' => 'rani@kampus.ac.id']);
    $this->mock(Dispatcher::class)->shouldReceive('send')->once()->andThrow(new RuntimeException('queue down'));

    expect(fn () => inviteCampus()->run())->toThrow(RuntimeException::class);
    Notification::fake();

    inviteCampus()->assertSuccessful();

    Notification::assertNothingSent();
    expect(CampusInvitation::query()->whereKey($user->id)->exists())->toBeTrue();
});

test('limit and interval spread a run', function (): void {
    Notification::fake();
    $users = User::factory()->count(3)->sequence(fn ($sequence) => ['email' => "a{$sequence->index}@kampus.ac.id"])->create();

    inviteCampus(['--limit' => 2, '--interval' => 60])->assertSuccessful();

    Notification::assertCount(2);
    Notification::assertSentTo($users[1], CampusInvitationNotification::class, fn (CampusInvitationNotification $mail): bool => now()->addSeconds(60)->equalTo($mail->delay));
    inviteCampus(['--limit' => 'x'])->assertFailed();
});

test('the send time is directly under account in the export and goes with the account', function (): void {
    $user = User::factory()->create(['email' => 'rani@kampus.ac.id']);
    $this->actingAs($user, 'web')->getJson('/api/v1/auth/account/export')->assertOk()
        ->assertJsonPath('data.account.campus_invitation_sent_at', null)
        ->assertJsonPath('data.account.campus_invitation_opted_out_at', null);

    inviteCampus()->assertSuccessful();

    $this->actingAs($user, 'web')->getJson('/api/v1/auth/account/export')->assertOk()
        ->assertJsonPath('data.account.campus_invitation_sent_at', now()->toAtomString());

    app(DeleteAccountAction::class)->handle($user);
    expect(CampusInvitation::query()->exists())->toBeFalse();
});

test('an objection is one statement, so a row a worker deletes meanwhile cannot lose it, and keeps its first time', function (): void {
    $user = User::factory()->create(['email' => 'rani@kampus.ac.id']);
    CampusInvitation::query()->insert(['user_id' => $user->id, 'queued_at' => now()]);
    $first = now()->toImmutable();
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (! str_starts_with($query->sql, 'select') && str_contains($query->sql, 'campus_invitations')) {
            $writes[] = $query->sql;
        }
    });

    app(InviteCampusAccountsAction::class)->leaveOut($user);
    expect($writes)->toHaveCount(1);

    $this->travel(1)->days();
    app(InviteCampusAccountsAction::class)->leaveOut($user);
    CampusInvitation::forgetUnsent($user->id);

    expect(CampusInvitation::query()->sole()->opted_out_at?->equalTo($first))->toBeTrue()
        ->and(CampusInvitation::markSent($user->id))->toBeFalse();
});
