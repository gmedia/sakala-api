<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/** Too many code emails for this account, address, institution, or installation. */
final class CampusVerificationRateLimitedException extends InstitutionVerificationRuleException
{
    public const CODE = 'CAMPUS_VERIFICATION_RATE_LIMITED';

    public const STATUS = 429;

    public const CONTEXT = ['retry_after_seconds' => 'integer'];

    public const DESCRIPTION = 'Too many code requests: 3 per hour per account, 3 per 24 hours per account and address, 30 code emails per hour per institution, or 200 per day in total (configurable). Never answered because of what other accounts asked for one address. `retry_after_seconds` says when the next one is allowed. Nothing was sent.';

    /**
     * @param  list<array{scope: 'institution'|'total', institution: string|null, limit: int, window_seconds: int}>  $sharedLimitsReached
     *                                                                                                                                     Shared limits that refused the request, for the admin notice; never part of the response.
     */
    public function __construct(
        public readonly int $retryAfterSeconds,
        public readonly array $sharedLimitsReached = [],
    ) {
        $minutes = max(1, (int) ceil($retryAfterSeconds / 60));

        parent::__construct("Terlalu banyak permintaan kode. Coba lagi sekitar {$minutes} menit lagi.");
    }

    /** @return array{retry_after_seconds: int} */
    public function context(): array
    {
        return ['retry_after_seconds' => $this->retryAfterSeconds];
    }
}
