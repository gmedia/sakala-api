<?php

declare(strict_types=1);

namespace App\Services\Auth;

/** The fixed rules and the configurable limits of two-factor authentication (audit/DESIGN_TAHAP3_2026-12-22.md, section 1). */
final class TwoFactorPolicy
{
    /** The issuer authenticator apps show next to the account email. */
    public const string ISSUER = 'Sakala';

    /** How long a new secret waits for its first code. */
    public const int ENROLMENT_MINUTES = 15;

    /** How long a login may wait for its second factor. */
    public const int CHALLENGE_SECONDS = 300;

    /** Recovery codes per set. */
    public const int RECOVERY_CODE_COUNT = 10;

    /** Failed login challenges within an hour that email the account owner. */
    public const int FAILED_CHALLENGES_BEFORE_ALERT = 10;

    /** Window of the hourly attempt budget, the failure count, and the alert email. */
    public const int ATTEMPT_WINDOW_SECONDS = 3600;

    /**
     * Whether an account may enrol. An account that already enrolled keeps its
     * challenge, and can manage or remove it, whatever this says.
     */
    public static function enabled(): bool
    {
        return config('sakala.two_factor.enabled') === true;
    }

    public function challengesPerMinute(): int
    {
        return max(1, (int) config('sakala.rate_limits.two_factor_challenge'));
    }

    public function challengesPerMinutePerIp(): int
    {
        return max(1, (int) config('sakala.rate_limits.two_factor_challenge_ip'));
    }

    /** Failed codes per hour per account, over login challenges and re-confirmations together. */
    public function failuresPerHour(): int
    {
        return max(1, (int) config('sakala.rate_limits.two_factor_failures'));
    }

    public function enrolmentConfirmationsPerMinute(): int
    {
        return max(1, (int) config('sakala.rate_limits.two_factor_enrol'));
    }

    /** How long a login or a confirmation counts as recent. */
    public static function reauthenticationSeconds(): int
    {
        return 60 * max(1, (int) config('sakala.account.reauthentication_minutes'));
    }
}
