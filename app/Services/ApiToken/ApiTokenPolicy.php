<?php

declare(strict_types=1);

namespace App\Services\ApiToken;

/**
 * The fixed rules and the configurable limits of personal access tokens
 * (api #130, design audit/DESIGN_API_TOKENS_CLI_2026-12-12.md). A token
 * belongs to one user, is bound to one workspace, never outlives its expiry,
 * and is stored as the SHA-256 of its plaintext only.
 */
final class ApiTokenPolicy
{
    /** The lifetimes a token may be given, in days, shortest first; never "does not expire". */
    public const EXPIRY_DAYS_OPTIONS = [7, 30, 90];

    /** The lifetime of a token created without `expires_in_days`. */
    public const DEFAULT_EXPIRY_DAYS = 30;

    /** `SAKALA_API_TOKEN_MAX_DAYS` when empty. */
    public const DEFAULT_MAX_DAYS = 90;

    /** `SAKALA_API_TOKENS_MAX_PER_USER` when empty: unexpired tokens one user may hold. */
    public const DEFAULT_MAX_PER_USER = 10;

    /** `SAKALA_API_TOKEN_CREATE_RATE_LIMIT` when empty: creations and regenerations per hour per user. */
    public const DEFAULT_CREATE_PER_HOUR = 10;

    /** `SAKALA_TOKEN_API_RATE_LIMIT` when empty: requests per minute per token on /api/token/v1. */
    public const DEFAULT_REQUESTS_PER_MINUTE = 120;

    /** `SAKALA_TOKEN_API_WRITE_RATE_LIMIT` when empty: deploys, rollbacks, cancels, and variable changes per minute per token. */
    public const DEFAULT_WRITES_PER_MINUTE = 20;

    /** Longest token name. */
    public const NAME_MAX_LENGTH = 100;

    /**
     * Last-used fields are written at most once per this many seconds per
     * token, unless the IP address or the user agent changed: a CLI following
     * logs would otherwise write on every poll.
     */
    public const LAST_USED_RESOLUTION_SECONDS = 60;

    /** `last_used_user_agent` keeps at most this many characters. */
    public const USER_AGENT_MAX_LENGTH = 255;

    /** `last_used_ip` column width: the longest IPv6 text form. */
    public const IP_MAX_LENGTH = 45;

    /** Pattern of a plaintext token, for secret scanning: `skl_pat_` + 40 random characters + crc32b. */
    public const PLAINTEXT_PATTERN = '/^skl_pat_[A-Za-z0-9]{40}[0-9a-f]{8}$/';

    public static function enabled(): bool
    {
        return config('sakala.api_tokens.enabled') === true;
    }

    public function maxPerUser(): int
    {
        return max(1, self::configuredInt('sakala.api_tokens.max_per_user', self::DEFAULT_MAX_PER_USER));
    }

    /** The longest lifetime allowed, at least the shortest option so a token can always be made. */
    public function maxDays(): int
    {
        return max(self::EXPIRY_DAYS_OPTIONS[0], self::configuredInt('sakala.api_tokens.max_days', self::DEFAULT_MAX_DAYS));
    }

    /** @return non-empty-list<int> the options at or below maxDays(); never empty, since maxDays() is at least the shortest */
    public function expiryDaysOptions(): array
    {
        $max = $this->maxDays();
        $shortest = self::EXPIRY_DAYS_OPTIONS[0];
        $longer = array_filter(array_slice(self::EXPIRY_DAYS_OPTIONS, 1), static fn (int $days): bool => $days <= $max);

        return [$shortest, ...array_values($longer)];
    }

    /** DEFAULT_EXPIRY_DAYS, or the longest allowed option when the cap is below it. */
    public function defaultExpiryDays(): int
    {
        $options = $this->expiryDaysOptions();

        return in_array(self::DEFAULT_EXPIRY_DAYS, $options, true) ? self::DEFAULT_EXPIRY_DAYS : $options[count($options) - 1];
    }

    /** The longest allowed option at or below `$days`, else the shortest; for keeping a token's lifetime on regeneration. */
    public function nearestAllowedDays(int $days): int
    {
        $options = $this->expiryDaysOptions();
        $nearest = $options[0];

        foreach ($options as $option) {
            if ($option <= $days) {
                $nearest = $option;
            }
        }

        return $nearest;
    }

    public function createPerHour(): int
    {
        return max(1, self::configuredInt('sakala.rate_limits.api_token_create', self::DEFAULT_CREATE_PER_HOUR));
    }

    public function requestsPerMinute(): int
    {
        return max(1, self::configuredInt('sakala.rate_limits.token_api', self::DEFAULT_REQUESTS_PER_MINUTE));
    }

    public function writesPerMinute(): int
    {
        return max(1, self::configuredInt('sakala.rate_limits.token_api_write', self::DEFAULT_WRITES_PER_MINUTE));
    }

    private static function configuredInt(string $key, int $default): int
    {
        $value = config($key);

        return is_numeric($value) ? (int) $value : $default;
    }
}
