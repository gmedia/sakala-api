<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/** Too many code emails for this account, address, institution, or installation. */
final class CampusVerificationRateLimitedException extends InstitutionVerificationRuleException
{
    public const CODE = 'CAMPUS_VERIFICATION_RATE_LIMITED';

    public const STATUS = 429;

    public const CONTEXT = ['retry_after_seconds' => 'integer'];

    public const DESCRIPTION = 'Too many code emails: 3 per hour per account, 3 per 24 hours per address, 30 per hour per institution, or 200 per day in total (configurable). `retry_after_seconds` says when the next one is allowed. Nothing was sent.';

    public function __construct(
        public readonly int $retryAfterSeconds,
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
