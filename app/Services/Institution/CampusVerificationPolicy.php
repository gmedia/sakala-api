<?php

declare(strict_types=1);

namespace App\Services\Institution;

use Carbon\CarbonImmutable;

/**
 * The fixed rules and the configurable limits of campus email verification
 * (ADR-025, decisions of 30 November 2026). This is the only place that
 * decides how long a code and a verification last, when reminders go out,
 * and how many claims and code emails are allowed.
 */
final class CampusVerificationPolicy
{
    /** Digits in a code. */
    public const CODE_DIGITS = 6;

    /** Minutes a code stays valid. */
    public const CODE_TTL_MINUTES = 30;

    /** Wrong codes accepted for one code; after that a new code is needed. */
    public const MAX_CODE_ATTEMPTS = 5;

    /** Months a confirmation lasts. */
    public const VALIDITY_MONTHS = 12;

    /** Days the profile still applies after `verified_until`, or after the user releases it. */
    public const GRACE_DAYS = 30;

    /** Days before `verified_until` the first reminder goes out. */
    public const FIRST_REMINDER_DAYS = 30;

    /** Days before `verified_until` the last reminder goes out. */
    public const LAST_REMINDER_DAYS = 7;

    /** Hours a pending claim whose code expired is kept before the sweep deletes it, with its address. */
    public const PENDING_RETENTION_HOURS = 24;

    /** Claims ended this many days ago are listed for an admin's review of their locked databases. */
    public const STALE_REVIEW_DAYS = 90;

    /** Share of `max_active` at which admins are told. */
    public const CAPACITY_WARNING_PERCENT = 80;

    /** New verifications of one institution within SPIKE_WINDOW_HOURS that admins are told about. */
    public const INSTITUTION_SPIKE_COUNT = 10;

    public const SPIKE_WINDOW_HOURS = 24;

    /** Verified and grace claims allowed at once when `SAKALA_CAMPUS_VERIFICATION_MAX_ACTIVE` is empty: the production start. */
    public const DEFAULT_MAX_ACTIVE = 20;

    public const DEFAULT_CODES_PER_USER_PER_HOUR = 3;

    /** Code requests one account may make for one address (canonical) per 24 hours. */
    public const DEFAULT_CODES_PER_USER_ADDRESS_PER_DAY = 3;

    /**
     * Emails one mailbox (canonical) may receive per 24 hours from every
     * account together. Past it the request gets the same answer and nothing
     * is sent, so nobody can lock the owner out or learn that the address was
     * asked for.
     */
    public const DEFAULT_CODES_PER_ADDRESS_PER_DAY = 10;

    public const DEFAULT_CODES_PER_INSTITUTION_PER_HOUR = 30;

    public const DEFAULT_CODES_PER_DAY = 200;

    private const PERCENT = 100;

    /** Whether the feature is on (`SAKALA_CAMPUS_VERIFICATION_ENABLED`). */
    public static function enabled(): bool
    {
        return config('sakala.campus_verification.enabled') === true;
    }

    public function maxActive(): int
    {
        return max(0, self::configuredOr('sakala.campus_verification.max_active', self::DEFAULT_MAX_ACTIVE));
    }

    /** The count of active claims at which admins are told, at least one. */
    public function capacityWarningAt(): int
    {
        return max(1, intdiv($this->maxActive() * self::CAPACITY_WARNING_PERCENT + self::PERCENT - 1, self::PERCENT));
    }

    /** @return list<string> Lowercase suffixes or registrable domains, without dots at either end. */
    public function emailSuffixes(): array
    {
        return self::domainList('sakala.campus_verification.email_suffixes');
    }

    /** @return list<string> Host suffixes refused by configuration. */
    public function blockedDomains(): array
    {
        return self::domainList('sakala.campus_verification.blocked_domains');
    }

    public function codesPerUserPerHour(): int
    {
        return max(1, self::configuredOr('sakala.campus_verification.codes_per_user_per_hour', self::DEFAULT_CODES_PER_USER_PER_HOUR));
    }

    public function codesPerUserAddressPerDay(): int
    {
        return max(1, self::configuredOr('sakala.campus_verification.codes_per_user_address_per_day', self::DEFAULT_CODES_PER_USER_ADDRESS_PER_DAY));
    }

    public function codesPerAddressPerDay(): int
    {
        return max(1, self::configuredOr('sakala.campus_verification.codes_per_address_per_day', self::DEFAULT_CODES_PER_ADDRESS_PER_DAY));
    }

    public function codesPerInstitutionPerHour(): int
    {
        return max(1, self::configuredOr('sakala.campus_verification.codes_per_institution_per_hour', self::DEFAULT_CODES_PER_INSTITUTION_PER_HOUR));
    }

    public function codesPerDay(): int
    {
        return max(1, self::configuredOr('sakala.campus_verification.codes_per_day', self::DEFAULT_CODES_PER_DAY));
    }

    public function codeExpiresAt(CarbonImmutable $sentAt): CarbonImmutable
    {
        return $sentAt->addMinutes(self::CODE_TTL_MINUTES);
    }

    public function verifiedUntil(CarbonImmutable $verifiedAt): CarbonImmutable
    {
        return $verifiedAt->addMonthsNoOverflow(self::VALIDITY_MONTHS);
    }

    public function graceEndsAt(CarbonImmutable $from): CarbonImmutable
    {
        return $from->addDays(self::GRACE_DAYS);
    }

    /** An unset or empty value (`KEY=` in .env) means the default. */
    private static function configuredOr(string $key, int $default): int
    {
        $value = config($key);

        return filled($value) ? (int) $value : $default;
    }

    /** @return list<string> */
    private static function domainList(string $key): array
    {
        $entries = array_map(
            static fn (string $entry): string => trim(strtolower(trim($entry)), '.'),
            explode(',', (string) config($key, '')),
        );

        return array_values(array_unique(array_filter($entries, static fn (string $entry): bool => $entry !== '')));
    }
}
