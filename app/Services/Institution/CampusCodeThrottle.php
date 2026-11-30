<?php

declare(strict_types=1);

namespace App\Services\Institution;

use App\Data\Institution\CampusEmailData;
use App\Exceptions\Institution\CampusVerificationRateLimitedException;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Limits code emails (ADR-025, section 9): per account per hour, per address
 * per 24 hours, per institution per hour, and in total per day. Counted only
 * when an email is about to go out, so a refused address costs nothing. A
 * notice to an address held by another account counts like a code, so the
 * answer stays the same and the owner cannot be flooded.
 */
final class CampusCodeThrottle
{
    private const HOUR = 3600;

    private const DAY = 86400;

    public function __construct(
        private readonly CampusVerificationPolicy $policy,
    ) {}

    /** @throws CampusVerificationRateLimitedException */
    public function attempt(int $userId, CampusEmailData $email): void
    {
        $buckets = [
            ['campus-code:user:'.$userId, $this->policy->codesPerUserPerHour(), self::HOUR],
            ['campus-code:address:'.hash('sha256', $email->canonical), $this->policy->codesPerAddressPerDay(), self::DAY],
            ['campus-code:institution:'.$email->institutionDomain, $this->policy->codesPerInstitutionPerHour(), self::HOUR],
            ['campus-code:all', $this->policy->codesPerDay(), self::DAY],
        ];

        $wait = 0;

        foreach ($buckets as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max($wait, 1, RateLimiter::availableIn($key));
            }
        }

        if ($wait > 0) {
            throw new CampusVerificationRateLimitedException($wait);
        }

        foreach ($buckets as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }
    }
}
