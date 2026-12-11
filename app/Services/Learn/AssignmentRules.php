<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\AssignmentCheckTrigger;

/**
 * The fixed rules of Learn assignments (ADR-026, slice A3, decisions 8 and
 * 9 of 30 November 2026). The check path rules are in AssignmentCheckPath.
 */
final class AssignmentRules
{
    public const TITLE_MAX_LENGTH = 120;

    /** Plain text, shown as text (design section 4). */
    public const DESCRIPTION_MAX_LENGTH = 2000;

    /** Assignments one class may hold, so the summaries and a check round stay bounded. */
    public const MAX_PER_CLASSROOM = 50;

    /** Checks kept per submission, newest first (design section 4). */
    public const CHECKS_KEPT = 20;

    /** The whole check request, from connecting to the response headers (decision 8). */
    public const CHECK_TIMEOUT_SECONDS = 10;

    /** Connecting to the Edge; a project that does not answer this fast is unreachable. */
    public const CHECK_CONNECT_TIMEOUT_SECONDS = 3;

    /** The User-Agent of a check, so a participant can tell it apart in their logs. */
    public const CHECK_USER_AGENT = 'Sakala-Learn-Check/1';

    /**
     * Answers a check after a deploy asks again instead of recording: the
     * Edge has not routed a new project yet (404, it polls its route table
     * every few seconds), or the app behind it is not taking requests yet
     * (502, 503). Any other answer, and the last try, is the result.
     */
    public const DEPLOY_CHECK_RETRY_STATUSES = [404, 502, 503];

    /**
     * The wait before each further try of a check after a deploy, in
     * seconds: four more tries over 30 seconds, then the answer counts.
     */
    public const DEPLOY_CHECK_RETRY_DELAYS_SECONDS = [2, 4, 8, 16];

    /** Seconds to wait before try $attempt + 1 of a check, or null when this answer is the result. */
    public static function deployCheckRetryDelay(AssignmentCheckTrigger $trigger, ?int $httpStatus, int $attempt): ?int
    {
        if ($trigger !== AssignmentCheckTrigger::Deploy || ! in_array($httpStatus, self::DEPLOY_CHECK_RETRY_STATUSES, true)) {
            return null;
        }

        return self::DEPLOY_CHECK_RETRY_DELAYS_SECONDS[$attempt] ?? null;
    }

    /** "Periksa ulang" for one project: requests per window (design section 12: 1 per project per minute). */
    public const DEFAULT_RECHECK_PER_PROJECT = 1;

    public const RECHECK_PROJECT_WINDOW_SECONDS = 60;

    /** "Periksa ulang" for a whole class: rounds per window (design section 12: 1 per class per 10 minutes). */
    public const DEFAULT_RECHECK_ROUNDS_PER_CLASSROOM = 1;

    public const RECHECK_ROUND_WINDOW_SECONDS = 600;

    public static function recheckPerProject(): int
    {
        return self::configuredOr('sakala.rate_limits.assignment_recheck', self::DEFAULT_RECHECK_PER_PROJECT);
    }

    public static function recheckRoundsPerClassroom(): int
    {
        return self::configuredOr('sakala.rate_limits.assignment_recheck_round', self::DEFAULT_RECHECK_ROUNDS_PER_CLASSROOM);
    }

    /** An unset or empty variable means the default; the limit never drops below 1. */
    private static function configuredOr(string $key, int $fallback): int
    {
        $value = config($key);

        return max(1, filled($value) ? (int) $value : $fallback);
    }
}
