<?php

declare(strict_types=1);

use App\Actions\Auth\ConfirmEmailVerificationAction;
use App\Actions\Institution\ConfirmCampusVerificationAction;
use App\Actions\Institution\InstallCampusProfileAction;
use App\Actions\Institution\RequestCampusVerificationAction;
use App\Actions\Institution\SweepCampusVerificationsAction;
use App\Enums\CampusSignupResult;
use App\Enums\InstitutionVerificationStatus;
use App\Enums\WorkspaceType;
use App\Exceptions\Institution\CampusEmailTakenException;
use App\Exceptions\Institution\CampusVerificationFullException;
use App\Models\InstitutionVerification;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Institution\CampusVerificationCode;
use App\Services\Runtime\PilotRuntimeLimitService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    config([
        'sakala.campus_verification.enabled' => true,
        'sakala.campus_verification.email_suffixes' => 'ac.id',
        'sakala.campus_verification.max_active' => 20,
    ]);
    Notification::fake();
    app(InstallCampusProfileAction::class)->handle('tes');
});

const CAMPUS_LOCKING_CODE = '246810';

/** A pending claim of a new account for $email, whose code is CAMPUS_LOCKING_CODE. */
function campusLockingPending(string $email): User
{
    $user = User::factory()->create();

    InstitutionVerification::factory()->create([
        'user_id' => $user->id,
        'status' => InstitutionVerificationStatus::Pending,
        'email' => $email,
        'canonical_email' => $email,
        'verified_at' => null,
        'verified_until' => null,
        'code_hash' => app(CampusVerificationCode::class)->hash(CAMPUS_LOCKING_CODE),
        'code_expires_at' => now()->addMinutes(30),
        'code_sent_at' => now(),
    ]);

    return $user;
}

test('two accounts confirming one address at once: confirmations are serialized and the second gets taken', function (): void {
    $first = campusLockingPending('rani@kampus.ac.id');
    $second = campusLockingPending('rani@kampus.ac.id');
    $action = app(ConfirmCampusVerificationAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $action->handle($first, CAMPUS_LOCKING_CODE),
        fn () => $action->handle($second, CAMPUS_LOCKING_CODE),
    );

    expect(lockTimeoutTable($blocked))->toBe('limit_profiles')
        ->and(fn () => $action->handle($second, CAMPUS_LOCKING_CODE))->toThrow(CampusEmailTakenException::class)
        ->and(InstitutionVerification::query()->active()->count())->toBe(1)
        ->and(InstitutionVerification::query()->active()->sole()->user_id)->toBe($first->id);
});

test('two accounts cannot both take the last place: the count runs under the campus profile row lock', function (): void {
    config(['sakala.campus_verification.max_active' => 1]);
    $first = campusLockingPending('a@kampus.ac.id');
    $second = campusLockingPending('b@kampus.ac.id');
    $action = app(ConfirmCampusVerificationAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $action->handle($first, CAMPUS_LOCKING_CODE),
        fn () => $action->handle($second, CAMPUS_LOCKING_CODE),
    );

    expect(lockTimeoutTable($blocked))->toBe('limit_profiles')
        ->and(fn () => $action->handle($second, CAMPUS_LOCKING_CODE))->toThrow(CampusVerificationFullException::class)
        ->and(InstitutionVerification::query()->active()->count())->toBe(1);
});

test('the partial unique index refuses a second active claim of one address on PostgreSQL', function (): void {
    InstitutionVerification::factory()->create(['canonical_email' => 'rani@kampus.ac.id']);

    expect(fn () => InstitutionVerification::factory()->create(['canonical_email' => 'rani@kampus.ac.id']))
        ->toThrow(UniqueConstraintViolationException::class, 'institution_verifications_active_email_unique');
});

test('a new code request and the sweep at once: the sweep waits on the pending claim and then keeps it', function (): void {
    $user = campusLockingPending('rani@kampus.ac.id');
    $claim = InstitutionVerification::query()->where('user_id', $user->id)->sole();
    // Stale: the old code expired more than a day ago, so the sweep would delete it.
    $claim->forceFill(['code_expires_at' => now()->subHours(25)])->save();
    $sweep = app(SweepCampusVerificationsAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => app(RequestCampusVerificationAction::class)->handle($user, 'rani@kampus.ac.id'),
        fn () => $sweep->handle(),
    );

    expect(lockTimeoutTable($blocked))->toBe('institution_verifications')
        ->and($blocked->getMessage())->toContain('delete');

    $sweep->handle();

    expect(InstitutionVerification::query()->whereKey($claim->id)->exists())->toBeTrue()
        ->and(InstitutionVerification::query()->whereKey($claim->id)->value('code_expires_at'))->not->toBeNull();
});

test('migrating down detaches campus profiles and fills null base fields with the personal defaults', function (): void {
    config(['sakala.pilot_limits.max_active_containers_per_workspace' => 7]);
    $user = campusLockingPending('rani@kampus.ac.id');
    app(ConfirmCampusVerificationAction::class)->handle($user, CAMPUS_LOCKING_CODE);
    $workspace = Workspace::query()->where('personal_user_id', $user->id)->sole();
    $profileId = $workspace->limit_profile_id;
    expect($profileId)->not->toBeNull();

    // By path, so later migrations stay in place.
    $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_11_30_000001_create_institution_verifications_tables.php'])->assertSuccessful();

    $row = DB::table('limit_profiles')->where('id', $profileId)->first();
    $defaults = app(PilotRuntimeLimitService::class)->limitsFor(new Workspace(['type' => WorkspaceType::Personal]));

    expect(DB::table('workspaces')->where('id', $workspace->id)->value('limit_profile_id'))->toBeNull()
        ->and((int) $row->max_active_containers)->toBe(7)
        ->and((int) $row->max_projects)->toBe($defaults->max_projects)
        ->and((int) $row->max_active_deployments)->toBe($defaults->max_active_deployments)
        ->and((int) $row->max_memory_mb)->toBe($defaults->max_memory_mb)
        ->and((int) $row->max_cpu_millis)->toBe($defaults->max_cpu_millis);

    $this->artisan('migrate')->assertSuccessful();
});

/** A new account whose unverified login email is $email, and the hash its confirmation page carries. */
function campusLockingSignup(string $email): User
{
    config([
        'sakala.email_link_confirmation_enabled' => true,
        'sakala.campus_verification.signup_enabled' => true,
    ]);

    return User::factory()->unverified()->create(['email' => $email]);
}

test('two new accounts racing for one mailbox: one claims it, and both emails end up verified', function (): void {
    // The same mailbox under two login emails.
    $first = campusLockingSignup('rani@kampus.ac.id');
    $second = campusLockingSignup('rani+dua@kampus.ac.id');
    $action = app(ConfirmCampusVerificationAction::class);
    User::query()->update(['email_verified_at' => now()]);

    $blocked = whileTransactionHoldsLocks(
        fn () => $action->handleLoginEmail($first, 'rani@kampus.ac.id'),
        fn () => $action->handleLoginEmail($second, 'rani+dua@kampus.ac.id'),
    );

    expect(lockTimeoutTable($blocked))->toBe('limit_profiles');

    User::query()->whereKey($second->id)->update(['email_verified_at' => null]);

    expect(app(ConfirmEmailVerificationAction::class)->handle($second->id, sha1('rani+dua@kampus.ac.id'), true))->toBe(CampusSignupResult::Refused)
        ->and($second->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and(InstitutionVerification::query()->active()->sole()->user_id)->toBe($first->id);
});

test('a code and the registration button racing for the last place: the count runs under the same lock', function (): void {
    config(['sakala.campus_verification.max_active' => 1]);
    $code = campusLockingPending('a@kampus.ac.id');
    $signup = campusLockingSignup('b@kampus.ac.id');
    $signup->markEmailAsVerified();
    $action = app(ConfirmCampusVerificationAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $action->handle($code, CAMPUS_LOCKING_CODE),
        fn () => $action->handleLoginEmail($signup, 'b@kampus.ac.id'),
    );

    expect(lockTimeoutTable($blocked))->toBe('limit_profiles')
        ->and(fn () => $action->handleLoginEmail($signup, 'b@kampus.ac.id'))->toThrow(CampusVerificationFullException::class)
        ->and(InstitutionVerification::query()->active()->count())->toBe(1);
});

test('two clicks at once verify and claim once: the second waits for the account', function (): void {
    $user = campusLockingSignup('rani@kampus.ac.id');
    $action = app(ConfirmEmailVerificationAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $action->handle($user->id, sha1('rani@kampus.ac.id'), true),
        fn () => $action->handle($user->id, sha1('rani@kampus.ac.id'), true),
    );

    expect(lockTimeoutTable($blocked))->toBe('users')
        ->and($action->handle($user->id, sha1('rani@kampus.ac.id'), true))->toBe(CampusSignupResult::Verified)
        ->and(InstitutionVerification::query()->count())->toBe(1);
});
