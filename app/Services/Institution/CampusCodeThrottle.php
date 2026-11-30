<?php

declare(strict_types=1);

namespace App\Services\Institution;

use App\Data\Institution\CampusEmailData;
use App\Exceptions\Institution\CampusVerificationRateLimitedException;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Limits code emails (ADR-025, section 9), counted per account so another
 * account can never use up someone else's attempts:
 *
 * - per account: 3 per hour, and 3 per address (canonical) per 24 hours;
 * - per institution 30 per hour, and 200 per day in total, so a burst cannot
 *   use up the email quota shared with password resets. The exception names
 *   which of these was reached, so the caller can tell admins once the
 *   transaction is over (CampusAdminNotifier::codeLimitReached()).
 *
 * These answer `429 CAMPUS_VERIFICATION_RATE_LIMITED`; none says anything
 * about a particular address. One mailbox also receives at most 10 emails per
 * 24 hours from every account together. Past that the request is answered
 * exactly as usual and nothing is sent (attempt() returns false): a 429 there
 * would tell the asker the address was asked for, and would lock its owner
 * out.
 *
 * Only requests that are about to send count toward the institution, total,
 * and mailbox limits. Callers hold the account's row lock.
 */
final class CampusCodeThrottle
{
    private const HOUR = 3600;

    private const DAY = 86400;

    public function __construct(
        private readonly CampusVerificationPolicy $policy,
    ) {}

    /**
     * Whether an email may go out now.
     *
     * @throws CampusVerificationRateLimitedException
     */
    public function attempt(int $userId, CampusEmailData $email): bool
    {
        $address = hash('sha256', $email->canonical);
        $own = [
            ['campus-code:user:'.$userId, $this->policy->codesPerUserPerHour(), self::HOUR],
            ['campus-code:user-address:'.$userId.':'.$address, $this->policy->codesPerUserAddressPerDay(), self::DAY],
        ];
        $shared = [
            'institution' => ['campus-code:institution:'.$email->institutionDomain, $this->policy->codesPerInstitutionPerHour(), self::HOUR],
            'total' => ['campus-code:all', $this->policy->codesPerDay(), self::DAY],
        ];

        $wait = 0;
        $sharedReached = [];

        foreach ($own as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait, 1, RateLimiter::availableIn($key));
            }
        }

        foreach ($shared as $scope => [$key, $max, $decay]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait, 1, RateLimiter::availableIn($key));
                $sharedReached[] = ['scope' => $scope, 'institution' => $scope === 'institution' ? $email->institutionDomain : null, 'limit' => $max, 'window_seconds' => $decay];
            }
        }

        if ($wait > 0) {
            throw new CampusVerificationRateLimitedException($wait, $sharedReached);
        }

        foreach ($own as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }

        $mailbox = 'campus-code:address:'.$address;

        if (RateLimiter::tooManyAttempts($mailbox, $this->policy->codesPerAddressPerDay())) {
            return false;
        }

        RateLimiter::hit($mailbox, self::DAY);

        foreach ($shared as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }

        return true;
    }
}
