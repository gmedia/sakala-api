<?php

declare(strict_types=1);

use App\Actions\Auth\ConfirmEmailVerificationAction;
use App\Actions\Auth\ResetPasswordAction;
use App\Actions\Institution\ConfirmCampusVerificationAction;
use App\Actions\Institution\InstallCampusProfileAction;
use App\Actions\Workspace\CreatePersonalWorkspaceAction;
use App\Data\Auth\PasswordResetData;
use App\Enums\InstitutionVerificationStatus;
use App\Enums\LimitProfileSource;
use App\Exceptions\Institution\CampusVerificationAccountUnverifiedException;
use App\Models\AuditEvent;
use App\Models\InstitutionDomain;
use App\Models\InstitutionVerification;
use App\Models\LimitProfile;
use App\Models\OAuthAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Auth\VerifyEmailNotification;
use App\Services\Institution\CampusVerificationCode;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'sakala.email_link_confirmation_enabled' => true,
        'sakala.email_delivery_enabled' => true,
        'sakala.campus_verification.enabled' => true,
        'sakala.campus_verification.signup_enabled' => true,
        'sakala.campus_verification.email_suffixes' => 'ac.id',
        'sakala.campus_verification.max_active' => 20,
        'sakala.databases.default_max_count' => 0,
        'sakala.databases.default_max_storage_mb' => 0,
    ]);
    Notification::fake();
    $this->campusProfile = app(InstallCampusProfileAction::class)->handle('tes')['profile'];
});

function newCampusAccount(string $email = 'rani@mhs.kampus.ac.id'): User
{
    return User::factory()->unverified()->create(['email' => $email]);
}

/** The query of the confirmation page the emailed link of $user leads to. */
function signupPageQuery(object $test, User $user): string
{
    $location = (string) $test->get(URL::temporarySignedRoute('verification.verify', now()->addHour(), ['user' => $user->id, 'hash' => sha1($user->email)]))
        ->assertRedirect()->headers->get('Location');

    return (string) parse_url($location, PHP_URL_QUERY);
}

/**
 * While $down is true, every query on the claims fails before it reaches the
 * database: a real SQL error would abort the transaction a PostgreSQL test
 * runs in, which a request outside a test does not have.
 */
function breakCampusClaims(bool &$down): void
{
    DB::connection()->beforeExecuting(function (string $sql) use (&$down): void {
        if ($down && str_contains($sql, 'institution_verifications')) {
            throw new RuntimeException('institution_verifications is down');
        }
    });
}

function pressSignupButton(object $test, string $query): TestResponse
{
    return $test->postJson("/api/v1/public/email/verify?{$query}");
}

test('the button verifies the login email and the campus address, with the profile, dates, and audit of the code path', function (): void {
    $user = newCampusAccount('rani+tugas@mhs.kampus.ac.id');
    $query = signupPageQuery($this, $user);

    expect($query)->toContain('campus=1')
        ->and(InstitutionVerification::query()->exists())->toBeFalse();

    pressSignupButton($this, $query)
        ->assertOk()
        ->assertExactJson(['data' => ['email_verified' => true, 'campus_verification' => 'verified']]);

    $claim = InstitutionVerification::query()->sole();
    $workspace = Workspace::query()->where('personal_user_id', $user->id)->sole();
    $event = AuditEvent::query()->where('action', 'institution_verification.verified')->sole();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and($claim->user_id)->toBe($user->id)
        ->and($claim->status)->toBe(InstitutionVerificationStatus::Verified)
        ->and($claim->email)->toBe('rani+tugas@mhs.kampus.ac.id')
        ->and($claim->canonical_email)->toBe('rani@mhs.kampus.ac.id')
        ->and($claim->institution_domain)->toBe('kampus.ac.id')
        ->and($claim->code_hash)->toBeNull()
        ->and($claim->verified_until?->equalTo($claim->verified_at->addMonthsNoOverflow(12)))->toBeTrue()
        ->and($workspace->limit_profile_id)->toBe($this->campusProfile->id)
        ->and($workspace->limit_profile_source)->toBe(LimitProfileSource::Institution)
        ->and($event->metadata)->toMatchArray(['user_id' => $user->id, 'renewal' => false, 'profile_applied' => true, 'proof' => 'login_email'])
        ->and(json_encode($event->metadata))->not->toContain('@');
    // No code or other campus email.
    Notification::assertNothingSentTo($user);
});

test('without the flag, the button, or the campus feature, only the email is verified', function (array $off): void {
    config($off);
    $user = newCampusAccount();
    $query = signupPageQuery($this, $user);

    if (config('sakala.email_link_confirmation_enabled')) {
        expect($query)->not->toContain('campus');
        pressSignupButton($this, $query)->assertOk()->assertJsonPath('data.campus_verification', null);
    }

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and(InstitutionVerification::query()->exists())->toBeFalse();
})->with([
    'signup flag off' => [['sakala.campus_verification.signup_enabled' => false]],
    'confirmation page off' => [['sakala.email_link_confirmation_enabled' => false]],
    'campus verification off' => [['sakala.campus_verification.enabled' => false]],
]);

test('the shipped flags are off', function (): void {
    $defaults = require config_path('sakala.php');

    expect($defaults['campus_verification']['signup_enabled'])->toBeFalse()
        ->and($defaults['email_link_confirmation_enabled'])->toBeFalse();
});

test('whatever refuses the campus claim, the email is verified', function (Closure $meanwhile): void {
    $user = newCampusAccount();
    $query = signupPageQuery($this, $user);
    expect($query)->toContain('campus=1');
    $meanwhile($user);
    $before = InstitutionVerification::query()->count();

    pressSignupButton($this, $query)
        ->assertOk()
        ->assertExactJson(['data' => ['email_verified' => true, 'campus_verification' => 'refused']]);

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and(InstitutionVerification::query()->count())->toBe($before)
        ->and(Workspace::query()->where('personal_user_id', $user->id)->whereNotNull('limit_profile_id')->exists())->toBeFalse();
})->with([
    'full' => [function (User $user): void {
        config(['sakala.campus_verification.max_active' => 1]);
        InstitutionVerification::factory()->create();
    }],
    'taken' => [fn (User $user) => InstitutionVerification::factory()->create(['email' => $user->email, 'canonical_email' => $user->email])],
    'blocked' => [fn (User $user) => InstitutionDomain::query()->create(['domain' => 'kampus.ac.id', 'blocked_at' => now()])],
    'revoked for this account' => [fn (User $user) => InstitutionVerification::factory()->create([
        'user_id' => $user->id, 'status' => InstitutionVerificationStatus::Revoked, 'email' => null, 'canonical_email' => null,
        'revoked_email_hash' => app(CampusVerificationCode::class)->emailHash($user->email),
    ])],
    'profile gone' => [fn (User $user) => LimitProfile::query()->whereNotNull('automatic_grant')->delete()],
    'flag turned off' => [fn (User $user) => config(['sakala.campus_verification.signup_enabled' => false])],
    'an unexpected failure' => [fn (User $user) => InstitutionVerification::saving(fn () => throw new RuntimeException('disk'))],
]);

test('an admin profile stays, and the address is verified all the same', function (): void {
    $user = newCampusAccount();
    $query = signupPageQuery($this, $user);
    $admin = LimitProfile::factory()->create();
    app(CreatePersonalWorkspaceAction::class)->handle($user)
        ->update(['limit_profile_id' => $admin->id, 'limit_profile_source' => LimitProfileSource::Admin]);

    pressSignupButton($this, $query)->assertOk()->assertJsonPath('data.campus_verification', 'verified');

    expect(Workspace::query()->where('personal_user_id', $user->id)->sole()->limit_profile_id)->toBe($admin->id);
});

test('an account from GitHub or Google, or without a password, keeps the code', function (Closure $given): void {
    $user = newCampusAccount();
    $given($user);
    $query = signupPageQuery($this, $user);

    expect($query)->not->toContain('campus');
    pressSignupButton($this, $query)->assertOk();
    expect(InstitutionVerification::query()->exists())->toBeFalse();
})->with([
    'provider linked' => [fn (User $user) => OAuthAccount::factory()->create(['user_id' => $user->id])],
    'no password' => [fn (User $user) => $user->forceFill(['password' => null])->save()],
]);

test('a password reset verifies the email but never claims, before or after the button', function (): void {
    $user = newCampusAccount();
    $query = signupPageQuery($this, $user);
    app(ResetPasswordAction::class)->handle(new PasswordResetData(email: $user->email, token: Password::broker()->createToken($user), password: 'Kata-Sandi-Baru-77!'));

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and(InstitutionVerification::query()->exists())->toBeFalse();

    pressSignupButton($this, $query)->assertOk()->assertJsonPath('data.campus_verification', 'refused');
    expect(InstitutionVerification::query()->exists())->toBeFalse();
});

test('a repeated click claims once and cannot bring back a released verification', function (): void {
    $user = newCampusAccount();
    $query = signupPageQuery($this, $user);

    pressSignupButton($this, $query)->assertOk()->assertJsonPath('data.campus_verification', 'verified');
    pressSignupButton($this, $query)->assertOk()->assertJsonPath('data.campus_verification', 'verified');
    expect(InstitutionVerification::query()->count())->toBe(1);

    $this->actingAs($user->fresh(), 'web')->deleteJson('/api/v1/auth/institution-verification')->assertOk()->assertJsonPath('data.status', 'grace');
    pressSignupButton($this, $query)->assertOk()->assertJsonPath('data.campus_verification', 'refused');
    expect(InstitutionVerification::query()->sole()->status)->toBe(InstitutionVerificationStatus::Grace);
});

test('changing the login email to a campus address does not claim it, and a claim survives a later change', function (): void {
    $user = User::factory()->create(['email' => 'rani@example.test', 'pending_email' => 'rani@kampus.ac.id']);
    $location = (string) $this->get(URL::temporarySignedRoute('email-change.confirm', now()->addHour(), ['user' => $user->id, 'hash' => sha1('rani@kampus.ac.id')]))->headers->get('Location');
    expect($location)->not->toContain('campus=1');
    $this->postJson('/api/v1/public/email/change?'.parse_url($location, PHP_URL_QUERY))->assertOk();
    expect($user->fresh()->email)->toBe('rani@kampus.ac.id')
        ->and(InstitutionVerification::query()->exists())->toBeFalse();

    $other = newCampusAccount('budi@kampus.ac.id');
    pressSignupButton($this, signupPageQuery($this, $other))->assertOk();
    $other->fresh()->update(['email' => 'budi@example.test']);
    expect(InstitutionVerification::query()->active()->sole()->email)->toBe('budi@kampus.ac.id');
});

test('the claim is refused for an address that is not the verified login email any more', function (): void {
    $user = User::factory()->create(['email' => 'rani@kampus.ac.id']);
    $action = app(ConfirmCampusVerificationAction::class);

    expect(fn () => $action->handleLoginEmail($user, 'budi@kampus.ac.id'))->toThrow(CampusVerificationAccountUnverifiedException::class)
        ->and(fn () => $action->handleLoginEmail(newCampusAccount(), 'rani@mhs.kampus.ac.id'))->toThrow(CampusVerificationAccountUnverifiedException::class)
        ->and(InstitutionVerification::query()->exists())->toBeFalse();
});

test('the email says in one sentence what the button does, or falls back to the code path', function (): void {
    $text = fn (User $user): string => (string) (new VerifyEmailNotification)->toMail($user)->render();
    $user = newCampusAccount();

    expect($text($user))->toContain('juga menyalakan verifikasi kampus')->toContain('1 database terkelola dengan total penyimpanan 256 MB')->toContain('lepas kapan saja')
        ->not->toContain('setelah masuk kamu juga bisa');

    config(['sakala.campus_verification.signup_enabled' => false]);
    expect($text($user))->toContain('setelah masuk kamu juga bisa')->not->toContain('juga menyalakan verifikasi kampus');
});

test('a failed campus lookup leaves the confirmation page and the button working', function (): void {
    $user = newCampusAccount();
    $down = true;
    breakCampusClaims($down);
    $query = signupPageQuery($this, $user);
    $down = false;

    expect($query)->not->toContain('campus');
    pressSignupButton($this, $query)->assertOk()->assertJsonPath('data.campus_verification', null);
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

test('a click that overlaps another waits for it, so it cannot answer before the claim is there', function (): void {
    $user = newCampusAccount();
    $query = signupPageQuery($this, $user);
    $free = null;
    // Runs between the commit of the email and the claim.
    Event::listen(Verified::class, function () use ($user, &$free): void {
        $free = Cache::lock(ConfirmEmailVerificationAction::lockKey($user->id), 1)->get();
    });

    pressSignupButton($this, $query)->assertOk()->assertJsonPath('data.campus_verification', 'verified');

    expect($free)->toBeFalse()
        ->and(Cache::lock(ConfirmEmailVerificationAction::lockKey($user->id), 1)->get())->toBeTrue();
});

test('a campus table that cannot be read at the click still leaves the email verified and answers', function (): void {
    $user = newCampusAccount();
    $query = signupPageQuery($this, $user);
    $down = true;
    breakCampusClaims($down);

    pressSignupButton($this, $query)->assertOk()->assertJsonPath('data.campus_verification', 'refused');
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});
