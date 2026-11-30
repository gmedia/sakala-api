<?php

declare(strict_types=1);

namespace App\Actions\Institution;

use App\Enums\LimitProfileGrant;
use App\Models\LimitProfile;
use App\Support\Admin\AdminAudit;
use Illuminate\Support\Facades\DB;

/**
 * Creates the "Kampus terverifikasi" limit profile with the numbers decided
 * on 30 November 2026 (ADR-025): one managed database, 256 MB in total, no
 * Valkey, no bucket, and every other field following the defaults of an
 * ordinary account (null). An operator runs it on purpose, so a self-hosted
 * installation never gets the profile by accident. Running it again leaves an
 * existing profile, and any admin edits to it, untouched.
 */
final class InstallCampusProfileAction
{
    public const NAME = 'Kampus terverifikasi';

    public const MAX_DATABASES = 1;

    public const MAX_DATABASE_STORAGE_MB = 256;

    /**
     * The fields the profile is created with; every field left out is null
     * and follows the defaults of an ordinary account.
     *
     * @return array<string, string|int>
     */
    public static function values(): array
    {
        return [
            'name' => self::NAME,
            'max_databases' => self::MAX_DATABASES,
            'max_database_storage_mb' => self::MAX_DATABASE_STORAGE_MB,
            'max_valkeys' => 0,
            'max_valkey_memory_mb' => 0,
            'max_buckets' => 0,
            'max_bucket_storage_mb' => 0,
        ];
    }

    /** @return array{profile: LimitProfile, created: bool} */
    public function handle(string $reason): array
    {
        return DB::transaction(function () use ($reason): array {
            $existing = LimitProfile::forGrant(LimitProfileGrant::CampusEmail);

            if ($existing !== null) {
                return ['profile' => $existing, 'created' => false];
            }

            $values = self::values();
            $profile = new LimitProfile($values);
            $profile->automatic_grant = LimitProfileGrant::CampusEmail;
            $profile->save();

            AdminAudit::recordFromConsole('limit_profile.created', $profile, $reason, [
                'values' => $values,
                'automatic_grant' => LimitProfileGrant::CampusEmail->value,
            ]);

            return ['profile' => $profile, 'created' => true];
        });
    }
}
