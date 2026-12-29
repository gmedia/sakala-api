<?php

declare(strict_types=1);

use App\Actions\Institution\InstallCampusProfileAction;
use App\Enums\InstitutionVerificationStatus;
use App\Enums\LegalDocument;
use App\Enums\LimitProfileSource;
use App\Models\InstitutionDomain;
use App\Models\InstitutionVerification;
use App\Models\LimitProfile;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Auth\VerifyEmailNotification;
use App\Services\Institution\CampusVerificationCode;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

const OFFER_URL = '/api/v1/auth/institution-verification';

beforeEach(function (): void {
    config([
        'sakala.campus_verification.enabled' => true,
        'sakala.campus_verification.email_suffixes' => 'ac.id',
        'sakala.campus_verification.max_active' => 20,
        'sakala.email_delivery_enabled' => true,
        'sakala.databases.default_max_count' => 0,
        'sakala.databases.default_max_storage_mb' => 0,
    ]);
    Notification::fake();
    $this->campusProfile = app(InstallCampusProfileAction::class)->handle('tes')['profile'];
});

function verificationMailText(User $user): string
{
    return (string) (new VerifyEmailNotification)->toMail($user)->render();
}

/** Situations in which campus verification cannot be started, or would give nothing. */
dataset('nothing to offer', [
    'the feature is off' => [fn () => config(['sakala.campus_verification.enabled' => false])],
    'the profile is not installed' => [fn () => LimitProfile::query()->whereNotNull('automatic_grant')->delete()],
    'the total limit is full' => [function (): void {
        config(['sakala.campus_verification.max_active' => 1]);
        InstitutionVerification::factory()->create();
    }],
    'the domain is blocked' => [fn () => InstitutionDomain::query()->create(['domain' => 'kampus.ac.id', 'blocked_at' => now()])],
    'no suffix is configured' => [fn () => config(['sakala.campus_verification.email_suffixes' => ''])],
    'the profile gives no database' => [fn () => LimitProfile::query()->whereNotNull('automatic_grant')->update(['max_databases' => 0])],
    'the profile lowers the storage of an ordinary account' => [function (): void {
        config(['sakala.databases.default_max_count' => 2, 'sakala.databases.default_max_storage_mb' => 512]);
        LimitProfile::query()->whereNotNull('automatic_grant')->update(['max_databases' => 3]);
    }],
    'an ordinary account has as much' => [fn () => config(['sakala.databases.default_max_count' => 2, 'sakala.databases.default_max_storage_mb' => 512])],
]);

test('registering with a campus address sends one email, which mentions campus verification', function (): void {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Rani',
        'email' => 'rani@mhs.kampus.ac.id',
        'password' => 'Kata-Sandi-Kuat-91!',
        'password_confirmation' => 'Kata-Sandi-Kuat-91!',
        'accept_terms' => true,
        'terms_version' => LegalDocument::Terms->currentVersion(),
        'acceptable_use_version' => LegalDocument::AcceptableUse->currentVersion(),
    ])->assertSuccessful();

    $user = User::query()->where('email', 'rani@mhs.kampus.ac.id')->sole();
    Notification::assertCount(1);
    Notification::assertSentTo($user, VerifyEmailNotification::class);

    expect(verificationMailText($user))
        ->toContain('setelah masuk kamu juga bisa memakai verifikasi kampus di Pengaturan, tab Kampus')
        ->toContain('1 database terkelola dengan total penyimpanan 256 MB');
});

test('the numbers in the email come from the installed profile', function (): void {
    $this->campusProfile->update(['max_databases' => 3, 'max_database_storage_mb' => 1536]);

    expect(verificationMailText(User::factory()->unverified()->create(['email' => 'rani@kampus.ac.id'])))
        ->toContain('3 database terkelola dengan total penyimpanan 1,5 GB')
        ->not->toContain('256 MB');
});

test('the email says nothing about campus verification for another address', function (string $email): void {
    expect(verificationMailText(User::factory()->unverified()->create(['email' => $email])))->not->toContain('kampus di Pengaturan');
})->with(['rani@example.test', 'rani@ac.id', 'rani@kampus.ac.id.example.test']);

test('the email says nothing when there is nothing to offer', function (Closure $given): void {
    $given();

    expect(verificationMailText(User::factory()->unverified()->create(['email' => 'rani@kampus.ac.id'])))->not->toContain('kampus di Pengaturan');
})->with('nothing to offer');

test('the email says nothing while another account holds the mailbox', function (): void {
    InstitutionVerification::factory()->create(['email' => 'rani@kampus.ac.id', 'canonical_email' => 'rani@kampus.ac.id']);

    expect(verificationMailText(User::factory()->unverified()->create(['email' => 'rani+dua@kampus.ac.id'])))->not->toContain('kampus di Pengaturan');
});

test('the status offers the installed profile to an account whose own email is a campus address', function (): void {
    $this->actingAs(User::factory()->create(['email' => 'rani@kampus.ac.id']), 'web')->getJson(OFFER_URL)
        ->assertOk()
        ->assertJsonPath('data.status', 'none')
        ->assertJsonPath('data.account_email_offer', ['max_databases' => 1, 'max_database_storage_mb' => 256]);

    $this->actingAs(User::factory()->create(['email' => 'rani@example.test']), 'web')->getJson(OFFER_URL)
        ->assertOk()
        ->assertJsonPath('data.account_email_offer', null)
        ->assertJsonStructure(['data' => ['account_email_offer']]);
});

test('the status offers nothing when a verification cannot start or would change nothing', function (Closure $given): void {
    $given();
    $response = $this->actingAs(User::factory()->create(['email' => 'rani@kampus.ac.id']), 'web')->getJson(OFFER_URL);

    config('sakala.campus_verification.enabled') === true
        ? $response->assertOk()->assertJsonPath('data.account_email_offer', null)
        : $response->assertNotFound();
})->with('nothing to offer');

test('the status offers nothing to an unverified account, without email delivery, or under an admin profile', function (): void {
    $this->actingAs(User::factory()->unverified()->create(['email' => 'a@kampus.ac.id']), 'web')->getJson(OFFER_URL)
        ->assertOk()->assertJsonPath('data.account_email_offer', null);

    $user = User::factory()->create(['email' => 'rani@kampus.ac.id']);
    config(['sakala.email_delivery_enabled' => false]);
    $this->actingAs($user, 'web')->getJson(OFFER_URL)->assertOk()->assertJsonPath('data.account_email_offer', null);

    config(['sakala.email_delivery_enabled' => true]);
    $this->actingAs($user, 'web')->getJson(OFFER_URL)->assertOk()->assertJsonPath('data.account_email_offer.max_databases', 1);
    Workspace::query()->where('personal_user_id', $user->id)->sole()
        ->update(['limit_profile_id' => LimitProfile::factory()->create()->id, 'limit_profile_source' => LimitProfileSource::Admin]);
    $this->actingAs($user, 'web')->getJson(OFFER_URL)->assertOk()->assertJsonPath('data.account_email_offer', null);
});

test('an active claim ends the offer, an ended one does not, and a revoked address stays without one', function (): void {
    $user = User::factory()->create(['email' => 'rani@kampus.ac.id']);
    $claim = InstitutionVerification::factory()->create(['user_id' => $user->id, 'email' => 'x@lain.ac.id', 'canonical_email' => 'x@lain.ac.id']);
    $offer = fn () => $this->actingAs($user, 'web')->getJson(OFFER_URL)->assertOk()->json('data.account_email_offer');

    expect($offer())->toBeNull();

    $claim->update(['status' => InstitutionVerificationStatus::Expired, 'email' => null, 'canonical_email' => null]);
    expect($offer())->toBe(['max_databases' => 1, 'max_database_storage_mb' => 256]);

    $claim->update([
        'status' => InstitutionVerificationStatus::Revoked,
        'revoked_email_hash' => app(CampusVerificationCode::class)->emailHash('rani@kampus.ac.id'),
    ]);
    expect($offer())->toBeNull();
});

test('the status never tells that another account holds the address', function (): void {
    InstitutionVerification::factory()->create(['email' => 'rani@kampus.ac.id', 'canonical_email' => 'rani@kampus.ac.id']);

    $this->actingAs(User::factory()->create(['email' => 'rani@kampus.ac.id']), 'web')->getJson(OFFER_URL)
        ->assertOk()
        ->assertJsonPath('data.account_email_offer', ['max_databases' => 1, 'max_database_storage_mb' => 256]);
});

test('the email goes out without the sentence when the campus lookup fails', function (): void {
    $user = User::factory()->unverified()->create(['email' => 'rani@kampus.ac.id']);
    Exceptions::fake();
    Schema::rename('institution_verifications', 'institution_verifications_away');

    expect(verificationMailText($user))->toContain('Verifikasi email')->not->toContain('kampus di Pengaturan');
    Exceptions::assertReported(QueryException::class);
});
