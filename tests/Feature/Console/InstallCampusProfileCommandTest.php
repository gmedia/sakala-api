<?php

declare(strict_types=1);

use App\Enums\LimitProfileGrant;
use App\Models\AuditEvent;
use App\Models\LimitProfile;
use App\Services\Institution\CampusProfileDefaultsCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

const CAMPUS_INSTALL = 'institutions:install-campus-profile';

const CAMPUS_BELOW_DEFAULTS = 'below the defaults of an ordinary account';

/**
 * Runs the command and returns its exit code and whole output; the lowered
 * limits are one bullet list, a single write the per-write output
 * expectations of artisan() can match only once.
 *
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function installCampusProfile(array $options): array
{
    $exitCode = Artisan::call(CAMPUS_INSTALL, $options);

    return [$exitCode, Artisan::output()];
}

/** The code defaults (2 databases, 512 MB) apply: `SAKALA_DATABASE_DEFAULT_*` unset, as on staging or a self-hosted node. */
function useCodeDatabaseDefaults(): void
{
    config(['sakala.databases.default_max_count' => null, 'sakala.databases.default_max_storage_mb' => null]);
}

test('it refuses to install a profile below the installation defaults and names every lowered limit', function (): void {
    useCodeDatabaseDefaults();

    [$exitCode, $output] = installCampusProfile(['--reason' => 'pasang']);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain(CAMPUS_BELOW_DEFAULTS)
        ->toContain('max_databases: default 2, profile 1')
        ->toContain('max_database_storage_mb: default 512, profile 256')
        ->toContain('SAKALA_DATABASE_DEFAULT_*')
        ->toContain('Nothing changed')
        ->and(LimitProfile::forGrant(LimitProfileGrant::CampusEmail))->toBeNull()
        ->and(AuditEvent::query()->count())->toBe(0);
});

test('it compares Valkey and bucket limits too', function (): void {
    config([
        'sakala.databases.default_max_count' => 0,
        'sakala.databases.default_max_storage_mb' => 0,
        'sakala.valkey.default_max_count' => 1,
        'sakala.valkey.default_max_memory_mb' => 64,
        'sakala.buckets.default_max_count' => 2,
        'sakala.buckets.default_max_storage_mb' => 1024,
    ]);

    [$exitCode, $output] = installCampusProfile(['--reason' => 'pasang']);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('max_valkeys: default 1, profile 0')
        ->toContain('max_valkey_memory_mb: default 64, profile 0')
        ->toContain('max_buckets: default 2, profile 0')
        ->toContain('max_bucket_storage_mb: default 1024, profile 0')
        ->not->toContain('max_databases:')
        ->and(LimitProfile::forGrant(LimitProfileGrant::CampusEmail))->toBeNull();
});

test('with --force it installs the profile anyway and prints the warning', function (): void {
    useCodeDatabaseDefaults();

    [$exitCode, $output] = installCampusProfile(['--reason' => 'pasang', '--force' => true]);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Created limit profile "Kampus terverifikasi"')
        ->toContain(CAMPUS_BELOW_DEFAULTS)
        ->toContain('max_databases: default 2, profile 1')
        ->toContain('max_database_storage_mb: default 512, profile 256');

    $profile = LimitProfile::forGrant(LimitProfileGrant::CampusEmail);

    expect($profile)->not->toBeNull()
        ->and($profile->max_databases)->toBe(1)
        ->and($profile->max_database_storage_mb)->toBe(256)
        ->and(AuditEvent::query()->where('action', 'limit_profile.created')->count())->toBe(1);
});

test('it installs without a warning when the defaults are not larger than the profile', function (int $databases, int $storageMb): void {
    config(['sakala.databases.default_max_count' => $databases, 'sakala.databases.default_max_storage_mb' => $storageMb]);

    $this->artisan(CAMPUS_INSTALL, ['--reason' => 'pasang'])
        ->expectsOutputToContain('Created limit profile "Kampus terverifikasi"')
        ->doesntExpectOutputToContain(CAMPUS_BELOW_DEFAULTS)
        ->assertSuccessful();

    expect(LimitProfile::forGrant(LimitProfileGrant::CampusEmail))->not->toBeNull();
})->with([
    'hosted defaults, no database' => [0, 0],
    'defaults equal to the profile' => [1, 256],
]);

test('rerunning it leaves an existing profile alone and warns when that profile is below the defaults', function (): void {
    config(['sakala.databases.default_max_count' => 0, 'sakala.databases.default_max_storage_mb' => 0]);
    $this->artisan(CAMPUS_INSTALL, ['--reason' => 'pasang'])->assertSuccessful();
    useCodeDatabaseDefaults();

    [$exitCode, $output] = installCampusProfile(['--reason' => 'ulang']);

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('already exists')
        ->toContain(CAMPUS_BELOW_DEFAULTS)
        ->toContain('max_databases: default 2, profile 1')
        ->toContain('max_database_storage_mb: default 512, profile 256')
        ->and(LimitProfile::query()->where('automatic_grant', LimitProfileGrant::CampusEmail)->count())->toBe(1);
});

test('the check ignores a null base field and reports a set one below the default', function (): void {
    config([
        'sakala.databases.default_max_count' => 0,
        'sakala.databases.default_max_storage_mb' => 0,
        'sakala.pilot_limits.max_projects_per_user' => 3,
    ]);
    $check = app(CampusProfileDefaultsCheck::class);

    expect($check->lowered(new LimitProfile(['name' => 'A', 'max_projects' => null])))->toBe([])
        ->and($check->lowered(new LimitProfile(['name' => 'B', 'max_projects' => 1])))
        ->toBe([['field' => 'max_projects', 'default' => 3, 'profile' => 1]]);
});
