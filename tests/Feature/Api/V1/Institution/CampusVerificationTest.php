<?php

declare(strict_types=1);

use App\Actions\Auth\DeleteAccountAction;
use App\Actions\Database\EnforceDatabaseStorageQuotaAction;
use App\Actions\Institution\InstallCampusProfileAction;
use App\Actions\Workspace\AssignLimitProfileAction;
use App\Enums\AgentCommandType;
use App\Enums\InstitutionVerificationStatus;
use App\Enums\LimitProfileGrant;
use App\Enums\LimitProfileSource;
use App\Enums\UserRole;
use App\Models\AgentCommand;
use App\Models\AuditEvent;
use App\Models\InstitutionDomain;
use App\Models\InstitutionVerification;
use App\Models\LimitProfile;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Institution\CampusEmailInUseNotification;
use App\Notifications\Institution\CampusVerificationCodeNotification;
use App\Notifications\Institution\CampusVerificationEndedNotification;
use App\Notifications\Institution\CampusVerificationGraceNotification;
use App\Notifications\Institution\CampusVerificationReminderNotification;
use App\Notifications\UserAlertNotification;
use App\Services\Runtime\PilotRuntimeLimitService;
use App\Support\Institution\CampusLimitsCopy;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const CAMPUS_URL = '/api/v1/auth/institution-verification';

beforeEach(function (): void {
    config([
        'sakala.campus_verification.enabled' => true,
        'sakala.campus_verification.email_suffixes' => 'ac.id',
        'sakala.campus_verification.max_active' => 20,
        // Hosted defaults: an ordinary account gets no database.
        'sakala.databases.default_max_count' => 0,
        'sakala.databases.default_max_storage_mb' => 0,
    ]);
    RateLimiter::clear('campus-code:all');
    Notification::fake();
    $this->campusProfile = app(InstallCampusProfileAction::class)->handle('tes')['profile'];
});

function campusRequest(object $test, User $user, string $email): TestResponse
{
    return $test->actingAs($user, 'web')->postJson(CAMPUS_URL, ['email' => $email]);
}

function campusConfirm(object $test, User $user, string $code): TestResponse
{
    return $test->actingAs($user, 'web')->postJson(CAMPUS_URL.'/confirm', ['code' => $code]);
}

/** The last code mailed to $address. */
function campusCodeFor(string $address): string
{
    $code = null;

    Notification::assertSentOnDemand(CampusVerificationCodeNotification::class, function (CampusVerificationCodeNotification $notification, array $channels, AnonymousNotifiable $notifiable) use ($address, &$code): bool {
        if ($notifiable->routes['mail'] !== $address) {
            return false;
        }

        $code = $notification->code;

        return true;
    });

    return (string) $code;
}

function campusVerify(object $test, User $user, string $email): void
{
    campusRequest($test, $user, $email)->assertAccepted();
    campusConfirm($test, $user, campusCodeFor(strtolower($email)))->assertOk()->assertJsonPath('data.status', 'verified');
}

function campusPersonal(User $user): Workspace
{
    return Workspace::query()->where('personal_user_id', $user->id)->firstOrFail();
}

function campusWrongCode(string $right): string
{
    return str_pad((string) (((int) $right + 1) % 1000000), 6, '0', STR_PAD_LEFT);
}

// ─── Feature flag ────────────────────────────────────────────────────────────

test('every endpoint answers 404 while campus verification is off, and the sweep does nothing', function (): void {
    $user = User::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $claim = InstitutionVerification::factory()->create(['verified_until' => now()->subDays(40)]);
    $domain = InstitutionDomain::query()->create(['domain' => 'kampus.ac.id']);
    config(['sakala.campus_verification.enabled' => false]);

    $this->actingAs($user, 'web')->getJson(CAMPUS_URL)->assertNotFound();
    $this->actingAs($user, 'web')->postJson(CAMPUS_URL, ['email' => 'a@kampus.ac.id'])->assertNotFound();
    $this->actingAs($user, 'web')->postJson(CAMPUS_URL.'/confirm', ['code' => '123456'])->assertNotFound();
    $this->actingAs($user, 'web')->deleteJson(CAMPUS_URL)->assertNotFound();
    $this->actingAs($admin, 'web')->getJson('/api/v1/admin/institution-verifications')->assertNotFound();
    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/institution-verifications/{$claim->id}/revoke", ['reason' => 'x'])->assertNotFound();
    $this->actingAs($admin, 'web')->getJson('/api/v1/admin/institution-domains')->assertNotFound();
    $this->actingAs($admin, 'web')->postJson('/api/v1/admin/institution-domains', ['domain' => 'a.ac.id', 'reason' => 'x'])->assertNotFound();
    $this->actingAs($admin, 'web')->patchJson("/api/v1/admin/institution-domains/{$domain->id}", ['reason' => 'x'])->assertNotFound();

    $this->artisan('institutions:sweep-verifications')->assertSuccessful();

    expect($claim->refresh()->status)->toBe(InstitutionVerificationStatus::Verified);
    Notification::assertNothingSent();

    $this->actingAs($user, 'web')->getJson('/api/v1/app/pilot-limits')
        ->assertOk()
        ->assertJsonPath('data.campus_verification.enabled', false);
});

test('a guest gets 401', function (): void {
    $this->getJson(CAMPUS_URL)->assertUnauthorized();
    $this->postJson(CAMPUS_URL, ['email' => 'a@kampus.ac.id'])->assertUnauthorized();
});

// ─── Happy path ──────────────────────────────────────────────────────────────

test('a code confirms a campus email and attaches the campus profile to the personal workspace', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user, 'web')->getJson(CAMPUS_URL)
        ->assertOk()
        ->assertJsonPath('data.status', 'none')
        ->assertJsonPath('data.pending', null)
        ->assertJsonPath('data.profile_applied', false);

    campusRequest($this, $user, '  Rani@MHS.Kampus.AC.ID ')
        ->assertAccepted()
        ->assertJsonPath('data.status', 'none')
        ->assertJsonPath('data.pending.email', 'rani@mhs.kampus.ac.id')
        ->assertJsonPath('data.pending.institution.domain', 'kampus.ac.id');

    $code = campusCodeFor('rani@mhs.kampus.ac.id');
    expect($code)->toMatch('/^\d{6}$/');

    $stored = InstitutionVerification::query()->sole();
    expect($stored->code_hash)->not->toBe($code)
        ->and($stored->code_hash)->toHaveLength(64)
        ->and($stored->toArray())->not->toHaveKey('code_hash');

    campusConfirm($this, $user, $code)
        ->assertOk()
        ->assertJsonPath('data.status', 'verified')
        ->assertJsonPath('data.email', 'rani@mhs.kampus.ac.id')
        ->assertJsonPath('data.institution.domain', 'kampus.ac.id')
        ->assertJsonPath('data.pending', null)
        ->assertJsonPath('data.profile_applied', true)
        ->assertJsonPath('data.profile_source', 'institution');

    $workspace = campusPersonal($user);
    expect($workspace->limit_profile_id)->toBe($this->campusProfile->id)
        ->and($workspace->limit_profile_source)->toBe(LimitProfileSource::Institution)
        ->and(InstitutionVerification::query()->sole()->verified_until->toDateString())->toBe(now()->addMonthsNoOverflow(12)->toDateString());

    $this->actingAs($user, 'web')->getJson('/api/v1/app/pilot-limits?workspace_id='.$workspace->id)
        ->assertOk()
        ->assertJsonPath('data.campus_verification.enabled', true)
        ->assertJsonPath('data.limit_profile.source', 'institution')
        ->assertJsonPath('data.quotas.max_databases', 1)
        ->assertJsonPath('data.quotas.max_database_storage_mb', 256)
        ->assertJsonPath('data.quotas.max_valkeys', 0)
        ->assertJsonPath('data.quotas.max_buckets', 0)
        // The null base fields follow an ordinary account.
        ->assertJsonPath('data.quotas.max_projects_per_user', (int) config('sakala.pilot_limits.max_projects_per_user'));
});

test('sending the same right code again answers the same status', function (): void {
    $user = User::factory()->create();
    campusRequest($this, $user, 'rani@kampus.ac.id')->assertAccepted();
    $code = campusCodeFor('rani@kampus.ac.id');

    campusConfirm($this, $user, $code)->assertOk();
    campusConfirm($this, $user, $code)->assertOk()->assertJsonPath('data.status', 'verified');
    campusConfirm($this, $user, campusWrongCode($code))->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_VERIFICATION_CODE_INVALID');

    expect(InstitutionVerification::query()->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', 'institution_verification.verified')->count())->toBe(1);
});

test('an account email under .ac.id still needs a code', function (): void {
    $user = User::factory()->create(['email' => 'dosen@kampus.ac.id', 'email_verified_at' => now()]);

    campusRequest($this, $user, 'dosen@kampus.ac.id')->assertAccepted();

    expect(campusPersonal($user)->limit_profile_id)->toBeNull();
    campusCodeFor('dosen@kampus.ac.id');
});

// ─── Matching ────────────────────────────────────────────────────────────────

test('only addresses under an allowed ICANN suffix with a registrable domain are accepted', function (string $email, ?string $institution): void {
    $user = User::factory()->create();
    $response = campusRequest($this, $user, $email);

    if ($institution === null) {
        $response->assertUnprocessable()
            ->assertJsonPath('code', 'CAMPUS_EMAIL_NOT_ELIGIBLE')
            ->assertJsonPath('reason', 'domain')
            ->assertJsonPath('message', 'Pakai email kampus dengan akhiran .ac.id, misalnya nama@mhs.kampusmu.ac.id.');
        Notification::assertNothingSent();

        return;
    }

    $response->assertAccepted()->assertJsonPath('data.pending.institution.domain', $institution);
})->with([
    'subdomain' => ['x@student.uinsaizu.ac.id', 'uinsaizu.ac.id'],
    'registrable domain' => ['x@uinsaizu.ac.id', 'uinsaizu.ac.id'],
    'IDN host' => ['x@mhs.bücher.ac.id', 'xn--bcher-kva.ac.id'],
    'bare suffix' => ['x@ac.id', null],
    'fake suffix' => ['x@kampus.ac.id.contoh.com', null],
    'look-alike' => ['x@kampusac.id', null],
    'other suffix' => ['x@sekolah.sch.id', null],
]);

test('an address the email rule refuses never reaches the matcher', function (): void {
    campusRequest($this, User::factory()->create(), 'x@kampus.ac.id.')->assertUnprocessable()->assertJsonValidationErrors('email');
    Notification::assertNothingSent();
});

test('a suffix entry may be a registrable domain, for a campus that self-hosts', function (): void {
    config(['sakala.campus_verification.email_suffixes' => 'uinsaizu.ac.id']);
    $user = User::factory()->create();

    campusRequest($this, $user, 'x@mhs.uinsaizu.ac.id')->assertAccepted();
    campusRequest($this, $user, 'x@kampus.ac.id')->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_EMAIL_NOT_ELIGIBLE');
});

test('no address is accepted while the suffix list is empty', function (): void {
    config(['sakala.campus_verification.email_suffixes' => '']);

    campusRequest($this, User::factory()->create(), 'x@kampus.ac.id')
        ->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_EMAIL_NOT_ELIGIBLE');
});

test('a blocked host suffix is refused before anything is sent, and existing claims stay', function (): void {
    $holder = User::factory()->create();
    campusVerify($this, $holder, 'a@alumni.kampus.ac.id');
    InstitutionDomain::query()->create(['domain' => 'alumni.kampus.ac.id', 'blocked_at' => now()]);
    config(['sakala.campus_verification.blocked_domains' => 'tamu.kampus.ac.id']);
    $user = User::factory()->create();

    campusRequest($this, $user, 'b@alumni.kampus.ac.id')->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_EMAIL_DOMAIN_BLOCKED');
    campusRequest($this, $user, 'b@x.tamu.kampus.ac.id')->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_EMAIL_DOMAIN_BLOCKED');
    campusRequest($this, $user, 'b@kampus.ac.id')->assertAccepted();

    expect(InstitutionVerification::query()->where('user_id', $holder->id)->sole()->status)->toBe(InstitutionVerificationStatus::Verified);
});

test('a block added between the code and the confirmation refuses the confirmation', function (): void {
    $user = User::factory()->create();
    campusRequest($this, $user, 'a@kampus.ac.id')->assertAccepted();
    InstitutionDomain::query()->create(['domain' => 'kampus.ac.id', 'blocked_at' => now()]);

    campusConfirm($this, $user, campusCodeFor('a@kampus.ac.id'))
        ->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_EMAIL_DOMAIN_BLOCKED');

    expect(campusPersonal($user)->limit_profile_id)->toBeNull();
});

// ─── Codes ───────────────────────────────────────────────────────────────────

test('five wrong codes spend the code, and each attempt is kept although the request fails', function (): void {
    $user = User::factory()->create();
    campusRequest($this, $user, 'a@kampus.ac.id')->assertAccepted();
    $code = campusCodeFor('a@kampus.ac.id');

    foreach (range(1, 5) as $attempt) {
        campusConfirm($this, $user, campusWrongCode($code))->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_VERIFICATION_CODE_INVALID');
        expect(InstitutionVerification::query()->sole()->code_attempts)->toBe($attempt);
    }

    campusConfirm($this, $user, $code)->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_VERIFICATION_CODE_INVALID');
    expect(campusPersonal($user)->limit_profile_id)->toBeNull()
        ->and(AuditEvent::query()->where('action', 'institution_verification.code_rejected')->count())->toBe(1);
});

test('a code expires after 30 minutes, and a new request replaces it', function (): void {
    $user = User::factory()->create();
    campusRequest($this, $user, 'a@kampus.ac.id')->assertAccepted();
    $first = campusCodeFor('a@kampus.ac.id');

    $this->travel(31)->minutes();
    campusConfirm($this, $user, $first)->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_VERIFICATION_CODE_INVALID');

    campusRequest($this, $user, 'b@kampus.ac.id')->assertAccepted();
    expect(InstitutionVerification::query()->count())->toBe(1);
    campusConfirm($this, $user, campusCodeFor('b@kampus.ac.id'))->assertOk()->assertJsonPath('data.email', 'b@kampus.ac.id');
});

test('confirming without a pending claim, or with a malformed code, is refused', function (): void {
    $user = User::factory()->create();

    campusConfirm($this, $user, '123456')->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_VERIFICATION_CODE_INVALID');
    campusConfirm($this, $user, '12a456')->assertUnprocessable()->assertJsonValidationErrors('code');
    campusRequest($this, $user, 'bukan-email')->assertUnprocessable()->assertJsonValidationErrors('email');
});

// ─── One email, one account ─────────────────────────────────────────────────

test('an address held by another account gets a notice instead of a code, with the same answer', function (): void {
    $holder = User::factory()->create();
    campusVerify($this, $holder, 'rani@kampus.ac.id');
    $other = User::factory()->create();
    $fresh = User::factory()->create();

    $taken = campusRequest($this, $other, 'Rani+tugas@kampus.ac.id')->assertAccepted();
    $free = campusRequest($this, $fresh, 'budi+tugas@kampus.ac.id')->assertAccepted();

    // Same shape and values apart from the address.
    expect(array_keys($taken->json('data')))->toBe(array_keys($free->json('data')))
        ->and(array_keys($taken->json('data.pending')))->toBe(array_keys($free->json('data.pending')))
        ->and($taken->json('data.status'))->toBe($free->json('data.status'));

    Notification::assertSentOnDemand(CampusEmailInUseNotification::class, fn ($n, $c, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'rani+tugas@kampus.ac.id');
    Notification::assertSentOnDemandTimes(CampusVerificationCodeNotification::class, 2);

    foreach (['000000', '123456', '999999'] as $guess) {
        campusConfirm($this, $other, $guess)->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_VERIFICATION_CODE_INVALID');
    }

    expect(campusPersonal($other)->limit_profile_id)->toBeNull();
});

test('two accounts with codes for one address: the first confirmation wins, the second gets 409', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();
    campusRequest($this, $first, 'rani@kampus.ac.id')->assertAccepted();
    $firstCode = campusCodeFor('rani@kampus.ac.id');
    campusRequest($this, $second, 'rani+lain@kampus.ac.id')->assertAccepted();
    $secondCode = campusCodeFor('rani+lain@kampus.ac.id');

    campusConfirm($this, $first, $firstCode)->assertOk();
    campusConfirm($this, $second, $secondCode)->assertConflict()->assertJsonPath('code', 'CAMPUS_EMAIL_TAKEN');

    expect(campusPersonal($second)->limit_profile_id)->toBeNull()
        ->and(InstitutionVerification::query()->active()->count())->toBe(1);
});

test('the database keeps an address active on one account and one active claim per account', function (): void {
    $claim = InstitutionVerification::factory()->create(['canonical_email' => 'rani@kampus.ac.id']);

    $pendingUser = User::factory()->create();
    InstitutionVerification::factory()->create(['user_id' => $pendingUser->id, 'status' => InstitutionVerificationStatus::Pending]);

    // Each violation inside a savepoint, so PostgreSQL keeps the test transaction usable.
    expect(fn () => DB::transaction(fn () => InstitutionVerification::factory()->create(['canonical_email' => 'rani@kampus.ac.id', 'status' => InstitutionVerificationStatus::Grace])))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => DB::transaction(fn () => InstitutionVerification::factory()->create(['user_id' => $claim->user_id])))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => DB::transaction(fn () => InstitutionVerification::factory()->create(['user_id' => $pendingUser->id, 'status' => InstitutionVerificationStatus::Pending])))
        ->toThrow(UniqueConstraintViolationException::class);

    // Ended claims never block.
    $before = InstitutionVerification::query()->count();
    InstitutionVerification::factory()->create(['canonical_email' => 'rani@kampus.ac.id', 'status' => InstitutionVerificationStatus::Expired]);
    expect(InstitutionVerification::query()->count())->toBe($before + 1);
});

test('changing the address keeps the account verified without a gap', function (): void {
    $user = User::factory()->create();
    campusVerify($this, $user, 'lama@kampus.ac.id');

    campusRequest($this, $user, 'baru@kampus2.ac.id')
        ->assertAccepted()
        ->assertJsonPath('data.status', 'verified')
        ->assertJsonPath('data.email', 'lama@kampus.ac.id')
        ->assertJsonPath('data.pending.email', 'baru@kampus2.ac.id');

    campusConfirm($this, $user, campusCodeFor('baru@kampus2.ac.id'))
        ->assertOk()
        ->assertJsonPath('data.email', 'baru@kampus2.ac.id')
        ->assertJsonPath('data.institution.domain', 'kampus2.ac.id');

    $old = InstitutionVerification::query()->where('institution_domain', 'kampus.ac.id')->sole();
    expect($old->status)->toBe(InstitutionVerificationStatus::Released)
        ->and($old->email)->toBeNull()
        ->and(campusPersonal($user)->limit_profile_source)->toBe(LimitProfileSource::Institution);

    // The old address is free for someone else at once.
    $other = User::factory()->create();
    campusVerify($this, $other, 'lama@kampus.ac.id');
});

// ─── Capacity and rate limits ────────────────────────────────────────────────

test('the installation limit refuses new accounts before any email, but never a renewal', function (): void {
    config(['sakala.campus_verification.max_active' => 1]);
    $holder = User::factory()->create();
    campusVerify($this, $holder, 'a@kampus.ac.id');
    Notification::fake();

    campusRequest($this, User::factory()->create(), 'b@kampus.ac.id')
        ->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_VERIFICATION_FULL');
    Notification::assertNothingSent();

    campusVerify($this, $holder, 'a@kampus.ac.id');
    expect(InstitutionVerification::query()->active()->count())->toBe(1);
});

test('the limit is checked again on confirm, so a place taken meanwhile is not passed', function (): void {
    config(['sakala.campus_verification.max_active' => 1]);
    $first = User::factory()->create();
    $second = User::factory()->create();
    campusRequest($this, $first, 'a@kampus.ac.id')->assertAccepted();
    campusRequest($this, $second, 'b@kampus.ac.id')->assertAccepted();

    campusConfirm($this, $first, campusCodeFor('a@kampus.ac.id'))->assertOk();
    campusConfirm($this, $second, campusCodeFor('b@kampus.ac.id'))->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_VERIFICATION_FULL');

    expect(InstitutionVerification::query()->active()->count())->toBe(1);
});

test('admins are told once when active claims reach 80 percent', function (): void {
    config(['sakala.campus_verification.max_active' => 5]);
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    foreach (range(1, 5) as $i) {
        campusVerify($this, User::factory()->create(), "m{$i}@kampus{$i}.ac.id");
    }

    Notification::assertSentToTimes($admin, UserAlertNotification::class, 1);
});

test('code requests are limited per account per hour', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 3) as $i) {
        campusRequest($this, $user, "a{$i}@kampus.ac.id")->assertAccepted();
    }

    campusRequest($this, $user, 'a4@kampus.ac.id')
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'CAMPUS_VERIFICATION_RATE_LIMITED')
        ->assertJsonStructure(['message', 'code', 'retry_after_seconds']);
    Notification::assertSentOnDemandTimes(CampusVerificationCodeNotification::class, 3);

    $this->travel(61)->minutes();
    campusRequest($this, $user, 'a4@kampus.ac.id')->assertAccepted();
});

test('regression: other accounts cannot lock the owner of an address out, and the answer never says it was asked for', function (): void {
    // Finding 1 of the review: three requests from strangers used to give the
    // owner a 429 for 24 hours and told them the address had been asked for.
    foreach (range(1, 3) as $i) {
        campusRequest($this, User::factory()->create(), "rani+{$i}@kampus.ac.id")->assertAccepted();
    }

    $owner = User::factory()->create();
    campusVerify($this, $owner, 'rani@kampus.ac.id');

    // Each account gets 3 requests for one address per 24 hours.
    $repeat = User::factory()->create();
    foreach (range(1, 3) as $i) {
        campusRequest($this, $repeat, 'budi@kampus.ac.id')->assertAccepted();
    }
    $this->travel(2)->hours();
    campusRequest($this, $repeat, 'budi@kampus.ac.id')->assertTooManyRequests()->assertJsonPath('code', 'CAMPUS_VERIFICATION_RATE_LIMITED');
});

test('regression: past 10 emails a day a mailbox gets nothing more, with the same answer', function (): void {
    foreach (range(1, 10) as $i) {
        campusRequest($this, User::factory()->create(), "sari+{$i}@kampus.ac.id")->assertAccepted();
    }
    Notification::assertSentOnDemandTimes(CampusVerificationCodeNotification::class, 10);

    $eleventh = User::factory()->create();
    $silent = campusRequest($this, $eleventh, 'sari@kampus.ac.id')->assertAccepted();
    $normal = campusRequest($this, User::factory()->create(), 'lain@kampus.ac.id')->assertAccepted();

    expect(array_keys($silent->json('data.pending')))->toBe(array_keys($normal->json('data.pending')))
        ->and($silent->json('data.status'))->toBe($normal->json('data.status'));
    Notification::assertSentOnDemandTimes(CampusVerificationCodeNotification::class, 11);
    Notification::assertSentOnDemand(CampusVerificationCodeNotification::class, fn ($n, $c, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'lain@kampus.ac.id');

    expect(InstitutionVerification::query()->where('user_id', $eleventh->id)->sole()->code_hash)->toBeNull();
    campusConfirm($this, $eleventh, '123456')->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_VERIFICATION_CODE_INVALID');
    expect(AuditEvent::query()->where('action', 'institution_verification.requested')->latest('id')->skip(1)->first()->metadata['delivery'])->toBe('nothing');
});

test('regression: the shared limits need a verified account and tell admins once when reached', function (): void {
    config(['sakala.campus_verification.codes_per_institution_per_hour' => 2]);
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    campusRequest($this, User::factory()->unverified()->create(), 'a@kampus.ac.id')
        ->assertForbidden()->assertJsonPath('code', 'CAMPUS_VERIFICATION_ACCOUNT_UNVERIFIED');
    Notification::assertNothingSent();

    campusRequest($this, User::factory()->create(), 'a@kampus.ac.id')->assertAccepted();
    campusRequest($this, User::factory()->create(), 'b@kampus.ac.id')->assertAccepted();
    campusRequest($this, User::factory()->create(), 'c@kampus.ac.id')->assertTooManyRequests();
    campusRequest($this, User::factory()->create(), 'd@kampus.ac.id')->assertTooManyRequests();
    // Another campus is not affected.
    campusRequest($this, User::factory()->create(), 'a@kampus2.ac.id')->assertAccepted();

    Notification::assertSentToTimes($admin, UserAlertNotification::class, 1);
    Notification::assertSentTo($admin, UserAlertNotification::class, fn (UserAlertNotification $n): bool => $n->title === 'Batas email kode kampus tercapai' && str_contains($n->message, 'kampus.ac.id'));
});

test('nothing is sent while the campus profile is not installed or email is off', function (): void {
    $user = User::factory()->create();
    LimitProfile::query()->whereKey($this->campusProfile->id)->delete();

    campusRequest($this, $user, 'a@kampus.ac.id')->assertServiceUnavailable()->assertJsonPath('code', 'CAMPUS_VERIFICATION_UNAVAILABLE');

    config(['sakala.email_delivery_enabled' => false]);
    campusRequest($this, $user, 'a@kampus.ac.id')->assertServiceUnavailable()->assertJsonPath('code', 'EMAIL_DELIVERY_UNAVAILABLE');

    Notification::assertNothingSent();
});

// ─── Admin wins, teams untouched ─────────────────────────────────────────────

test('an admin profile wins over the campus profile in every direction', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $pilot = LimitProfile::factory()->create(['name' => 'Pilot GMEDIA']);
    $user = User::factory()->create();
    $personal = campusPersonal($user);
    app(AssignLimitProfileAction::class)->handle($admin, $personal, $pilot, 'pilot');

    // Verification succeeds, the admin profile stays.
    campusVerify($this, $user, 'a@kampus.ac.id');
    $this->actingAs($user, 'web')->getJson(CAMPUS_URL)
        ->assertJsonPath('data.status', 'verified')
        ->assertJsonPath('data.profile_applied', false)
        ->assertJsonPath('data.profile_source', 'admin');
    expect($personal->refresh()->limit_profile_id)->toBe($pilot->id);

    // The admin removes theirs: the campus profile takes over.
    $this->actingAs($admin, 'web')
        ->putJson("/api/v1/admin/workspaces/{$personal->id}/limit-profile", ['limit_profile_id' => null, 'reason' => 'selesai pilot'])
        ->assertOk()
        ->assertJsonPath('data.limit_profile.id', $this->campusProfile->id)
        ->assertJsonPath('data.limit_profile_source', 'institution');

    // The admin attaches one over it, even the campus profile itself: source admin.
    $this->actingAs($admin, 'web')
        ->putJson("/api/v1/admin/workspaces/{$personal->id}/limit-profile", ['limit_profile_id' => $this->campusProfile->id, 'reason' => 'dosen'])
        ->assertOk()
        ->assertJsonPath('data.limit_profile_source', 'admin');

    // The claim ends: an admin's profile is never detached.
    $claim = InstitutionVerification::query()->where('user_id', $user->id)->sole();
    $this->travelTo($claim->verified_until->addDays(31));
    $this->artisan('institutions:sweep-verifications')->assertSuccessful();
    $this->artisan('institutions:sweep-verifications')->assertSuccessful();

    expect($claim->refresh()->status)->toBe(InstitutionVerificationStatus::Expired)
        ->and($personal->refresh()->limit_profile_id)->toBe($this->campusProfile->id)
        ->and($personal->limit_profile_source)->toBe(LimitProfileSource::Admin);
});

test('a profile attached without a source counts as an admin profile', function (): void {
    $pilot = LimitProfile::factory()->create();
    $user = User::factory()->create();
    campusPersonal($user)->forceFill(['limit_profile_id' => $pilot->id, 'limit_profile_source' => null])->save();

    campusVerify($this, $user, 'a@kampus.ac.id');

    expect(campusPersonal($user)->limit_profile_id)->toBe($pilot->id);
});

test('a team workspace is never touched', function (): void {
    $user = User::factory()->create();
    $teamProfile = LimitProfile::factory()->create();
    $team = teamWorkspace($user, [], ['limit_profile_id' => $teamProfile->id]);
    $bareTeam = teamWorkspace($user);

    campusVerify($this, $user, 'a@kampus.ac.id');
    $this->actingAs($user, 'web')->deleteJson(CAMPUS_URL)->assertOk();
    $this->travel(31)->days();
    $this->artisan('institutions:sweep-verifications')->assertSuccessful();

    expect($team->refresh()->limit_profile_id)->toBe($teamProfile->id)
        ->and($bareTeam->refresh()->limit_profile_id)->toBeNull()
        ->and(AuditEvent::query()->where('action', 'workspace.limit_profile_changed')->whereIn('subject_id', [$team->id, $bareTeam->id])->count())->toBe(0);
});

// ─── Timeline ────────────────────────────────────────────────────────────────

test('reminders at 30 and 7 days, grace at the end, then the profile is released and the databases lock', function (): void {
    $user = User::factory()->create(['email' => 'rani@example.test']);
    campusVerify($this, $user, 'rani@kampus.ac.id');
    $personal = campusPersonal($user);
    $node = databaseNode();
    databaseIn($personal, $node, ['size_bytes' => 10 * 1024 * 1024]);
    $claim = InstitutionVerification::query()->sole();
    $until = $claim->verified_until;
    Notification::fake();

    $sweep = fn () => $this->artisan('institutions:sweep-verifications')->assertSuccessful();

    $this->travelTo($until->subDays(29));
    $sweep();
    $sweep();
    Notification::assertSentToTimes($user, CampusVerificationReminderNotification::class, 1);
    Notification::assertSentOnDemandTimes(CampusVerificationReminderNotification::class, 1);

    $this->travelTo($until->subDays(6));
    $sweep();
    $sweep();
    Notification::assertSentToTimes($user, CampusVerificationReminderNotification::class, 2);

    $this->travelTo($until->addMinute());
    $sweep();
    $sweep();
    expect($claim->refresh()->status)->toBe(InstitutionVerificationStatus::Grace)
        ->and($claim->grace_ends_at->toAtomString())->toBe($until->addDays(30)->toAtomString())
        ->and($personal->refresh()->limit_profile_source)->toBe(LimitProfileSource::Institution);
    Notification::assertSentToTimes($user, CampusVerificationGraceNotification::class, 1);

    $this->travelTo($until->addDays(30)->addMinute());
    $sweep();
    $sweep();
    expect($claim->refresh()->status)->toBe(InstitutionVerificationStatus::Expired)
        ->and($claim->email)->toBeNull()
        ->and($claim->canonical_email)->toBeNull()
        ->and($personal->refresh()->limit_profile_id)->toBeNull()
        ->and($personal->limit_profile_source)->toBeNull();
    Notification::assertSentToTimes($user, CampusVerificationEndedNotification::class, 1);
    Notification::assertSentTo($user, CampusVerificationEndedNotification::class, fn (CampusVerificationEndedNotification $n): bool => $n->databasesLocked);

    app(EnforceDatabaseStorageQuotaAction::class)->handle();
    expect(AgentCommand::query()->where('type', AgentCommandType::LockDatabase)->count())->toBe(1);

    $this->actingAs($user, 'web')->getJson(CAMPUS_URL)
        ->assertJsonPath('data.status', 'expired')
        ->assertJsonPath('data.email', null)
        ->assertJsonPath('data.profile_applied', false);

    // Verifying again brings the profile back; the quota sweep then unlocks.
    campusVerify($this, $user, 'rani@kampus.ac.id');
    expect($personal->refresh()->limit_profile_source)->toBe(LimitProfileSource::Institution)
        ->and(app(PilotRuntimeLimitService::class)->limitsFor($personal)->max_database_storage_mb)->toBe(256);
});

test('a claim already past both reminder thresholds gets one reminder', function (): void {
    $user = User::factory()->create();
    InstitutionVerification::factory()->create(['user_id' => $user->id, 'verified_until' => now()->addDays(3)]);

    $this->artisan('institutions:sweep-verifications')->assertSuccessful();
    $this->artisan('institutions:sweep-verifications')->assertSuccessful();

    Notification::assertSentToTimes($user, CampusVerificationReminderNotification::class, 1);
});

test('the sweep clears stale pending claims and spent code hashes', function (): void {
    $user = User::factory()->create();
    campusVerify($this, $user, 'a@kampus.ac.id');
    $other = User::factory()->create();
    campusRequest($this, $other, 'b@kampus.ac.id')->assertAccepted();

    $this->travel(25)->hours();
    $this->artisan('institutions:sweep-verifications')->assertSuccessful();

    expect(InstitutionVerification::query()->where('user_id', $other->id)->exists())->toBeFalse()
        ->and(InstitutionVerification::query()->where('user_id', $user->id)->sole()->code_hash)->toBeNull();
});

test('the sweep runs hourly on one server', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'institutions:sweep-verifications'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
});

// ─── Release and revoke ──────────────────────────────────────────────────────

test('releasing starts the 30-day grace at once and keeps the address held', function (): void {
    $user = User::factory()->create();
    campusVerify($this, $user, 'a@kampus.ac.id');

    $this->actingAs($user, 'web')->deleteJson(CAMPUS_URL)
        ->assertOk()
        ->assertJsonPath('data.status', 'grace')
        ->assertJsonPath('data.profile_applied', true);
    $this->actingAs($user, 'web')->deleteJson(CAMPUS_URL)->assertOk()->assertJsonPath('data.status', 'grace');

    $claim = InstitutionVerification::query()->sole();
    expect($claim->grace_ends_at->toDateString())->toBe(now()->addDays(30)->toDateString());
    Notification::assertSentToTimes($user, CampusVerificationGraceNotification::class, 1);

    $other = User::factory()->create();
    campusRequest($this, $other, 'a@kampus.ac.id')->assertAccepted();
    Notification::assertSentOnDemand(CampusEmailInUseNotification::class);

    // The holder may verify again during grace.
    campusVerify($this, $user, 'a@kampus.ac.id');
    expect(InstitutionVerification::query()->where('user_id', $user->id)->active()->sole()->status)->toBe(InstitutionVerificationStatus::Verified);
});

test('releasing discards a pending code', function (): void {
    $user = User::factory()->create();
    campusRequest($this, $user, 'a@kampus.ac.id')->assertAccepted();

    $this->actingAs($user, 'web')->deleteJson(CAMPUS_URL)->assertOk()->assertJsonPath('data.pending', null);

    expect(InstitutionVerification::query()->count())->toBe(0);
});

test('an admin revokes a claim without grace, and cannot revoke it twice', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $user = User::factory()->create();
    campusVerify($this, $user, 'a@kampus.ac.id');
    $claim = InstitutionVerification::query()->sole();

    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/institution-verifications/{$claim->id}/revoke", [])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');

    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/institution-verifications/{$claim->id}/revoke", ['reason' => 'Dipakai bergantian'])
        ->assertOk()
        ->assertJsonPath('data.status', 'revoked')
        ->assertJsonPath('data.email', null)
        ->assertJsonPath('data.revoked_reason', 'Dipakai bergantian')
        ->assertJsonPath('data.user.id', $user->id);

    expect(campusPersonal($user)->limit_profile_id)->toBeNull();
    Notification::assertSentTo($user, CampusVerificationEndedNotification::class, fn (CampusVerificationEndedNotification $n): bool => $n->revokedReason === 'Dipakai bergantian');

    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/institution-verifications/{$claim->id}/revoke", ['reason' => 'lagi'])
        ->assertConflict()
        ->assertJsonPath('code', 'INSTITUTION_VERIFICATION_NOT_ACTIVE')
        ->assertJsonPath('status', 'revoked');

    $this->actingAs($user, 'web')->getJson(CAMPUS_URL)->assertJsonPath('data.status', 'revoked');
});

// ─── Admin lists, domains, and the rest of the contract ──────────────────────

test('admins list claims with filters and manage institution domains', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $user = User::factory()->create();
    campusVerify($this, $user, 'a@kampus.ac.id');
    InstitutionVerification::factory()->create(['status' => InstitutionVerificationStatus::Expired, 'email' => null, 'canonical_email' => null, 'ended_at' => now()->subDays(91), 'institution_domain' => 'lama.ac.id']);

    $this->actingAs($admin, 'web')->getJson('/api/v1/admin/institution-verifications?status=verified')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.email', 'a@kampus.ac.id');
    $this->actingAs($admin, 'web')->getJson('/api/v1/admin/institution-verifications?stale=1')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.institution_domain', 'lama.ac.id');
    $this->actingAs($admin, 'web')->getJson('/api/v1/admin/institution-verifications?domain=kampus.ac.id')
        ->assertOk()->assertJsonCount(1, 'data');
    $this->actingAs($admin, 'web')->getJson("/api/v1/admin/users/{$user->id}")
        ->assertOk()->assertJsonPath('data.campus_verification.status', 'verified');

    $created = $this->actingAs($admin, 'web')->postJson('/api/v1/admin/institution-domains', [
        'domain' => 'Kampus.AC.ID.', 'name' => 'Universitas Kampus', 'reason' => 'nama resmi',
    ])->assertOk()->assertJsonPath('data.domain', 'kampus.ac.id')->assertJsonPath('data.blocked', false);

    // The same domain again updates the row.
    $this->actingAs($admin, 'web')->postJson('/api/v1/admin/institution-domains', ['domain' => 'kampus.ac.id', 'reason' => 'cek'])
        ->assertOk()->assertJsonPath('data.name', 'Universitas Kampus');

    $this->actingAs($user, 'web')->getJson(CAMPUS_URL)->assertJsonPath('data.institution.name', 'Universitas Kampus');

    $id = $created->json('data.id');
    $this->actingAs($admin, 'web')->patchJson("/api/v1/admin/institution-domains/{$id}", ['blocked' => true, 'blocked_reason' => 'pendaftaran terbuka', 'reason' => 'abuse'])
        ->assertOk()->assertJsonPath('data.blocked', true)->assertJsonPath('data.blocked_reason', 'pendaftaran terbuka');
    campusRequest($this, User::factory()->create(), 'b@kampus.ac.id')->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_EMAIL_DOMAIN_BLOCKED');

    $this->actingAs($admin, 'web')->patchJson("/api/v1/admin/institution-domains/{$id}", ['blocked' => false, 'reason' => 'sudah ditutup'])
        ->assertOk()->assertJsonPath('data.blocked', false)->assertJsonPath('data.blocked_reason', null);
    $this->actingAs($admin, 'web')->postJson('/api/v1/admin/institution-domains', ['domain' => 'bukan domain', 'reason' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('domain');
    $this->actingAs($admin, 'web')->getJson('/api/v1/admin/institution-domains?search=universitas')
        ->assertOk()->assertJsonCount(1, 'data');

    expect(AuditEvent::query()->where('action', 'like', 'institution_domain.%')->count())->toBe(3);
});

test('no audit event of campus verification holds an email address', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $user = User::factory()->create();
    campusVerify($this, $user, 'rani@kampus.ac.id');
    campusRequest($this, User::factory()->create(), 'rani@kampus.ac.id')->assertAccepted();
    $claim = InstitutionVerification::query()->active()->sole();
    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/institution-verifications/{$claim->id}/revoke", ['reason' => 'tes'])->assertOk();

    $events = AuditEvent::query()->where('action', 'like', 'institution_verification.%')->get();

    expect($events->pluck('action')->all())->toContain('institution_verification.requested', 'institution_verification.verified', 'institution_verification.revoked');

    foreach ($events as $event) {
        expect(json_encode($event->metadata))->not->toContain('@');
    }
});

test('the account export and account deletion cover campus claims', function (): void {
    $user = User::factory()->create();
    campusVerify($this, $user, 'a@kampus.ac.id');

    $this->actingAs($user, 'web')->getJson('/api/v1/auth/account/export')
        ->assertOk()
        ->assertJsonPath('data.account.institution_verifications.0.status', 'verified')
        ->assertJsonPath('data.account.institution_verifications.0.email', 'a@kampus.ac.id');

    app(DeleteAccountAction::class)->handle($user);
    expect(InstitutionVerification::query()->count())->toBe(0);
});

test('the install command creates the decided profile once and leaves admin edits alone', function (): void {
    $profile = LimitProfile::forGrant(LimitProfileGrant::CampusEmail);

    expect($profile)->not->toBeNull()
        ->and($profile->name)->toBe('Kampus terverifikasi')
        ->and($profile->max_databases)->toBe(1)
        ->and($profile->max_database_storage_mb)->toBe(256)
        ->and($profile->max_valkeys)->toBe(0)
        ->and($profile->max_valkey_memory_mb)->toBe(0)
        ->and($profile->max_buckets)->toBe(0)
        ->and($profile->max_bucket_storage_mb)->toBe(0)
        ->and($profile->max_projects)->toBeNull()
        ->and($profile->max_memory_mb)->toBeNull()
        ->and($profile->max_worker_containers)->toBeNull();

    $profile->update(['max_database_storage_mb' => 512]);

    $this->artisan('institutions:install-campus-profile', ['--reason' => 'ulang'])->assertSuccessful();

    expect(LimitProfile::query()->where('automatic_grant', 'campus_email')->count())->toBe(1)
        ->and($profile->refresh()->max_database_storage_mb)->toBe(512);

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $this->actingAs($admin, 'web')->getJson("/api/v1/admin/limit-profiles/{$profile->id}")
        ->assertOk()
        ->assertJsonPath('data.automatic_grant', 'campus_email')
        ->assertJsonPath('data.max_projects', null);
});

test('a null base field of a profile follows the default of the workspace type', function (): void {
    $profile = LimitProfile::factory()->create(['max_projects' => null, 'max_active_deployments' => null, 'max_memory_mb' => 2048]);
    $user = User::factory()->create();
    $personal = campusPersonal($user);
    $team = teamWorkspace($user);
    $limits = app(PilotRuntimeLimitService::class);
    $personalDefault = $limits->limitsFor($personal);
    $teamDefault = $limits->limitsFor($team);

    $personal->forceFill(['limit_profile_id' => $profile->id])->save();
    $team->forceFill(['limit_profile_id' => $profile->id])->save();

    expect($limits->limitsFor($personal->refresh()))
        ->max_projects->toBe($personalDefault->max_projects)
        ->max_active_deployments->toBe($personalDefault->max_active_deployments)
        ->max_memory_mb->toBe(2048)
        ->and($limits->limitsFor($team->refresh()))
        ->max_projects->toBe($teamDefault->max_projects)
        ->max_active_deployments->toBe($teamDefault->max_active_deployments);
});

// ─── Regressions from the review of PR #222 ──────────────────────────────────

test('regression: a revoked account cannot claim the same address again until an admin allows it', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $user = User::factory()->create();
    campusVerify($this, $user, 'rani@kampus.ac.id');
    // A renewal asked before the revoke.
    campusRequest($this, $user, 'rani@kampus.ac.id')->assertAccepted();
    $renewalCode = campusCodeFor('rani@kampus.ac.id');
    $claim = InstitutionVerification::query()->where('user_id', $user->id)->active()->sole();

    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/institution-verifications/{$claim->id}/revoke", ['reason' => 'dipakai bergantian'])
        ->assertOk()
        ->assertJsonPath('data.blocks_reclaim', true)
        ->assertJsonPath('data.reclaim_allowed_at', null);

    // (B) the pending renewal is gone with the revoke.
    expect(InstitutionVerification::query()->where('user_id', $user->id)->where('status', 'pending')->exists())->toBeFalse();
    campusConfirm($this, $user, $renewalCode)->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_VERIFICATION_CODE_INVALID');

    // (A) the same mailbox, also with +tag or other case, is refused for this account only.
    campusRequest($this, $user, 'Rani+lagi@kampus.ac.id')->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_EMAIL_REVOKED');
    campusRequest($this, $user, 'budi@kampus.ac.id')->assertAccepted();
    campusVerify($this, User::factory()->create(), 'rani@kampus.ac.id');

    // No new copy of the address is kept on the revoked claim.
    $revoked = $claim->refresh();
    expect($revoked->email)->toBeNull()
        ->and($revoked->canonical_email)->toBeNull()
        ->and($revoked->revoked_email_hash)->toHaveLength(64)
        ->and($revoked->toArray())->not->toHaveKey('revoked_email_hash');

    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/institution-verifications/{$claim->id}/allow-reclaim", [])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/institution-verifications/{$claim->id}/allow-reclaim", ['reason' => 'sudah dijelaskan'])
        ->assertOk()
        ->assertJsonPath('data.status', 'revoked')
        ->assertJsonPath('data.blocks_reclaim', false);
    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/institution-verifications/{$claim->id}/allow-reclaim", ['reason' => 'lagi'])
        ->assertConflict()->assertJsonPath('code', 'INSTITUTION_VERIFICATION_NOT_BLOCKING');

    expect(AuditEvent::query()->where('action', 'institution_verification.reclaim_allowed')->sole()->metadata['reason'])->toBe('sudah dijelaskan');

    // The address is held by the other account now, so this one gets the usual 202 without a code.
    $this->travel(61)->minutes();
    campusRequest($this, $user, 'rani@kampus.ac.id')->assertAccepted();
});

test('regression: a revoked pending claim blocks its address for the account too', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $user = User::factory()->create();
    campusRequest($this, $user, 'rani@kampus.ac.id')->assertAccepted();
    $claim = InstitutionVerification::query()->sole();

    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/institution-verifications/{$claim->id}/revoke", ['reason' => 'spam'])->assertOk();

    campusRequest($this, $user, 'rani@kampus.ac.id')->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_EMAIL_REVOKED');
});

test('regression: quoted local parts, comments, and non-ASCII are refused, so one mailbox has one canonical form', function (string $email, ?string $code): void {
    $holder = User::factory()->create();
    campusVerify($this, $holder, 'rani@kampus.ac.id');

    $response = campusRequest($this, User::factory()->create(), $email)->assertUnprocessable();

    // Dots in the wrong place never pass the email rule; the rest reach the
    // matcher, which says how to write the address instead of asking for a
    // domain the address already has.
    $code === null
        ? $response->assertJsonValidationErrors('email')
        : $response->assertJsonPath('code', $code)
            ->assertJsonPath('reason', 'address')
            ->assertJsonPath('message', 'Tulis email kampusmu tanpa tanda kutip, tanda kurung, atau huruf beraksen, misalnya nama@mhs.kampusmu.ac.id.');
    expect(InstitutionVerification::query()->active()->count())->toBe(1)
        ->and(InstitutionVerification::query()->where('status', 'pending')->count())->toBe(0);
})->with([
    'quoted' => ['"rani"@kampus.ac.id', 'CAMPUS_EMAIL_NOT_ELIGIBLE'],
    'quoted with spaces' => ['"r a n i"@kampus.ac.id', 'CAMPUS_EMAIL_NOT_ELIGIBLE'],
    'comment' => ['rani(c)@kampus.ac.id', 'CAMPUS_EMAIL_NOT_ELIGIBLE'],
    'non-ASCII' => ['ranï@kampus.ac.id', 'CAMPUS_EMAIL_NOT_ELIGIBLE'],
    'double dot' => ['ra..ni@kampus.ac.id', null],
    'leading dot' => ['.rani@kampus.ac.id', null],
]);

test('regression: the spike notice counts only new verifications and fires once per window', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $isSpike = fn (UserAlertNotification $n): bool => $n->title === 'Lonjakan verifikasi kampus';
    $users = User::factory()->count(9)->create();

    foreach ($users as $i => $user) {
        campusVerify($this, $user, "m{$i}@kampus.ac.id");
    }

    // Renewals and changes of address do not count.
    campusVerify($this, $users[0], 'm0@kampus.ac.id');
    campusVerify($this, $users[1], 'baru1@kampus.ac.id');
    $this->travel(61)->minutes();
    campusVerify($this, $users[2], 'm2@kampus.ac.id');
    Notification::assertNotSentTo($admin, UserAlertNotification::class, $isSpike);
    expect(InstitutionVerification::query()->where('is_renewal', true)->count())->toBe(3);

    // The tenth and eleventh new ones: one notice, not two.
    campusVerify($this, User::factory()->create(), 'm10@kampus.ac.id');
    campusVerify($this, User::factory()->create(), 'm11@kampus.ac.id');

    Notification::assertSentToTimes($admin, UserAlertNotification::class, 1);
    Notification::assertSentTo($admin, UserAlertNotification::class, $isSpike);
});

test('regression: the capacity notice fires at or above 80 percent, once per window', function (): void {
    config(['sakala.campus_verification.max_active' => 5]);
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    // 3 of 5 already active when the threshold (4) is first passed by a jump.
    InstitutionVerification::factory()->count(4)->create();
    campusVerify($this, User::factory()->create(), 'a@kampus9.ac.id');

    Notification::assertSentToTimes($admin, UserAlertNotification::class, 1);
});

test('regression: the admin API cannot delete the campus profile', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($admin, 'web')->deleteJson("/api/v1/admin/limit-profiles/{$this->campusProfile->id}", ['reason' => 'bersih-bersih'])
        ->assertConflict()
        ->assertJsonPath('code', 'LIMIT_PROFILE_AUTOMATIC')
        ->assertJsonPath('automatic_grant', 'campus_email');

    expect(LimitProfile::query()->whereKey($this->campusProfile->id)->exists())->toBeTrue();
});

test('regression: the admin create endpoint still requires the five base fields while the flag is off', function (): void {
    config(['sakala.campus_verification.enabled' => false]);
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    $this->actingAs($admin, 'web')->postJson('/api/v1/admin/limit-profiles', ['name' => 'Tanpa dasar', 'reason' => 'x'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['max_projects', 'max_active_containers', 'max_active_deployments', 'max_memory_mb', 'max_cpu_millis']);
});

test('regression: asking for a new code keeps a pending claim whose old code went stale', function (): void {
    $user = User::factory()->create();
    campusRequest($this, $user, 'a@kampus.ac.id')->assertAccepted();
    $this->travel(25)->hours();

    campusRequest($this, $user, 'a@kampus.ac.id')->assertAccepted();
    $this->artisan('institutions:sweep-verifications')->assertSuccessful();

    expect(InstitutionVerification::query()->where('user_id', $user->id)->where('status', 'pending')->exists())->toBeTrue();
    campusConfirm($this, $user, campusCodeFor('a@kampus.ac.id'))->assertOk();
});

// ─── Staging findings, 30 November ───────────────────────────────────────────

/** Subject and every line of an email, as one string. */
function campusMailText(MailMessage $mail): string
{
    return implode(' ', [(string) $mail->subject, ...$mail->introLines, ...$mail->outroLines]);
}

test('regression: campus refusals write nothing to the log, so no address reaches it', function (): void {
    $records = [];
    Event::listen(MessageLogged::class, function (MessageLogged $record) use (&$records): void {
        $records[] = $record;
    });
    $user = User::factory()->create();

    campusRequest($this, $user, 'uji.sakala@gmail.com')->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_EMAIL_NOT_ELIGIBLE');
    campusRequest($this, $user, '"uji"@mhs.kampus.ac.id')->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_EMAIL_NOT_ELIGIBLE');
    campusRequest($this, $user, 'uji.sakala@mhs.kampus.ac.id')->assertAccepted();
    campusConfirm($this, $user, campusWrongCode(campusCodeFor('uji.sakala@mhs.kampus.ac.id')))
        ->assertUnprocessable()->assertJsonPath('code', 'CAMPUS_VERIFICATION_CODE_INVALID');

    $errors = array_filter($records, fn (MessageLogged $record): bool => in_array($record->level, ['error', 'critical', 'alert', 'emergency'], true));
    $withAddress = array_filter($records, fn (MessageLogged $record): bool => str_contains($record->message.json_encode(array_map(
        fn (mixed $value): mixed => $value instanceof Throwable ? $value->getMessage().$value->getTraceAsString() : $value,
        $record->context,
    )), 'uji'));

    expect($errors)->toBe([])
        ->and($withAddress)->toBe([]);
});

test('regression: with an admin profile, the grace and end notices say the limits do not change', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $user = User::factory()->create();
    app(AssignLimitProfileAction::class)->handle($admin, campusPersonal($user), LimitProfile::factory()->create(['name' => 'Bucket E2E']), 'uji');
    campusVerify($this, $user, 'a@kampus.ac.id');
    Notification::fake();

    $this->actingAs($user, 'web')->deleteJson(CAMPUS_URL)->assertOk()->assertJsonPath('data.status', 'grace');

    Notification::assertSentTo($user, UserAlertNotification::class, fn (UserAlertNotification $n): bool => $n->title === 'Verifikasi kampus berakhir'
        && str_contains($n->message, CampusLimitsCopy::UNCHANGED)
        && ! str_contains($n->message, 'masih berlaku'));
    Notification::assertSentTo($user, CampusVerificationGraceNotification::class, function (CampusVerificationGraceNotification $n) use ($user): bool {
        $text = campusMailText($n->toMail($user));

        return ! $n->campusLimits && str_contains($text, CampusLimitsCopy::UNCHANGED) && ! str_contains($text, 'masih berlaku');
    });

    $this->travel(31)->days();
    $this->artisan('institutions:sweep-verifications')->assertSuccessful();

    Notification::assertSentTo($user, UserAlertNotification::class, fn (UserAlertNotification $n): bool => $n->title === 'Verifikasi kampus berakhir'
        && $n->message === CampusLimitsCopy::UNCHANGED);
    Notification::assertNotSentTo($user, UserAlertNotification::class, fn (UserAlertNotification $n): bool => str_contains($n->message, 'batas akun biasa'));
    Notification::assertSentTo($user, CampusVerificationEndedNotification::class, function (CampusVerificationEndedNotification $n) use ($user): bool {
        $text = campusMailText($n->toMail($user));

        return ! $n->profileReleased && str_contains($text, CampusLimitsCopy::UNCHANGED) && ! str_contains($text, 'batas akun biasa') && ! str_contains($text, 'dilepas.');
    });
});

test('with the campus profile, the grace notice still says the campus limits carry on', function (): void {
    $user = User::factory()->create();
    campusVerify($this, $user, 'a@kampus.ac.id');
    Notification::fake();

    $this->actingAs($user, 'web')->deleteJson(CAMPUS_URL)->assertOk();

    Notification::assertSentTo($user, UserAlertNotification::class, fn (UserAlertNotification $n): bool => str_starts_with($n->message, 'Batas "Kampus terverifikasi" masih berlaku sampai'));
    Notification::assertSentTo($user, CampusVerificationGraceNotification::class, fn (CampusVerificationGraceNotification $n): bool => $n->campusLimits);
});

test('regression: a revocation gives the admin reason in the app as well as by email', function (bool $adminProfile, string $consequence): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $user = User::factory()->create();

    if ($adminProfile) {
        app(AssignLimitProfileAction::class)->handle($admin, campusPersonal($user), LimitProfile::factory()->create(), 'uji');
    }

    campusVerify($this, $user, 'a@kampus.ac.id');
    $claim = InstitutionVerification::query()->sole();
    Notification::fake();

    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/institution-verifications/{$claim->id}/revoke", ['reason' => 'Dipakai bergantian'])->assertOk();

    Notification::assertSentTo($user, UserAlertNotification::class, fn (UserAlertNotification $n): bool => $n->title === 'Verifikasi kampus dicabut'
        && $n->message === "Alasan dari admin: Dipakai bergantian. {$consequence}");
    Notification::assertSentTo($user, CampusVerificationEndedNotification::class, function (CampusVerificationEndedNotification $n) use ($user, $adminProfile): bool {
        $text = campusMailText($n->toMail($user));

        return $n->profileReleased === ! $adminProfile && str_contains($text, 'Alasan dari admin: Dipakai bergantian.');
    });
})->with([
    'campus profile' => [false, 'Workspace pribadimu kembali memakai batas akun biasa. Verifikasi email kampus lagi kapan saja untuk memakai batas kampus.'],
    'admin profile' => [true, CampusLimitsCopy::UNCHANGED],
]);
