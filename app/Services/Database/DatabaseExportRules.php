<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Services\Auth\TwoFactorPolicy;
use App\Support\Formatting\ByteSize;
use Carbon\CarbonImmutable;

/**
 * Limits of "Unduh isi database" (docs/DATABASE.md, "Ekspor isi database").
 * The operator's settings, with the defaults the maintainer approved; what is
 * a constant here belongs to the contract with the agent or to the security
 * of the link, and is not a setting.
 */
final class DatabaseExportRules
{
    public const int DEFAULT_LIFETIME_HOURS = 24;

    /** Above the default storage quota of 512 MB: a locked database sits just over its quota. */
    public const int DEFAULT_MAX_DATABASE_MB = 1024;

    public const int DEFAULT_MAX_FILE_MB = 512;

    public const int DEFAULT_MAX_PER_DATABASE = 3;

    public const int DEFAULT_MAX_PER_WORKSPACE = 5;

    /** Three of the largest files. */
    public const int DEFAULT_BUCKET_QUOTA_MB = 1536;

    public const int DEFAULT_REQUESTS_PER_HOUR = 10;

    public const int DEFAULT_LINKS_PER_HOUR = 10;

    /** Window of max_per_database and max_per_workspace. */
    public const int WINDOW_HOURS = 24;

    /** How long exports wait after the account gained a way to confirm itself, or became an owner. */
    public const int ACCOUNT_WAIT_HOURS = 24;

    /** How long the agent lets pg_dump run; its own limit is the same. */
    public const int DUMP_TIMEOUT_SECONDS = 600;

    /** How long an export waits for its node before it is given up. */
    public const int QUEUE_MINUTES = 60;

    /** Outlasts the queue, the dump, and the upload, so the URL still works when the node gets to it. */
    public const int UPLOAD_URL_MINUTES = 90;

    public const int LINK_MINUTES = 5;

    /** How long the row stays after its file is gone. */
    public const int ROW_RETENTION_DAYS = 30;

    /** A file this long past its expiry means every way of deleting it failed (platform:health). */
    public const int OVERDUE_HOURS = 2;

    /**
     * Whether owners may ask for exports and links at all. Needs two-factor
     * authentication to be on, because `auth/confirm` answers 404 without it
     * and every request asks for a confirmation.
     */
    public static function enabled(): bool
    {
        return config('sakala.database_exports.enabled') === true
            && TwoFactorPolicy::enabled()
            && DatabaseExportStorage::isConfigured();
    }

    /** enabled(), and the workspace is in the pilot when there is one. */
    public static function enabledFor(string $workspaceId): bool
    {
        if (! self::enabled()) {
            return false;
        }

        $ids = array_filter(array_map(trim(...), explode(',', (string) config('sakala.database_exports.workspace_ids'))));

        return $ids === [] || in_array($workspaceId, $ids, true);
    }

    public static function lifetimeHours(): int
    {
        return self::positive('lifetime_hours', self::DEFAULT_LIFETIME_HOURS);
    }

    public static function maxDatabaseBytes(): int
    {
        return self::positive('max_database_mb', self::DEFAULT_MAX_DATABASE_MB) * ByteSize::BYTES_PER_MEGABYTE;
    }

    public static function maxFileBytes(): int
    {
        return self::positive('max_file_mb', self::DEFAULT_MAX_FILE_MB) * ByteSize::BYTES_PER_MEGABYTE;
    }

    public static function maxPerDatabase(): int
    {
        return self::positive('max_per_database', self::DEFAULT_MAX_PER_DATABASE);
    }

    public static function maxPerWorkspace(): int
    {
        return self::positive('max_per_workspace', self::DEFAULT_MAX_PER_WORKSPACE);
    }

    public static function bucketQuotaMb(): int
    {
        return self::positive('bucket_quota_mb', self::DEFAULT_BUCKET_QUOTA_MB);
    }

    public static function bucketQuotaBytes(): int
    {
        return self::bucketQuotaMb() * ByteSize::BYTES_PER_MEGABYTE;
    }

    public static function windowStart(): CarbonImmutable
    {
        return CarbonImmutable::now()->subHours(self::WINDOW_HOURS);
    }

    private static function positive(string $setting, int $default): int
    {
        $value = (int) config('sakala.database_exports.'.$setting);

        return $value > 0 ? $value : $default;
    }
}
