<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/** "Periksa ulang" was asked again too soon (design section 12). */
final class AssignmentCheckRateLimitedException extends ClassroomRuleException
{
    public const CODE = 'ASSIGNMENT_CHECK_RATE_LIMITED';

    public const STATUS = 429;

    public const CONTEXT = ['retry_after' => 'integer'];

    public const DESCRIPTION = 'Checking again is limited per project (1 per minute by default, `SAKALA_ASSIGNMENT_RECHECK_RATE_LIMIT`) and per class for a round of every participant (1 per 10 minutes by default, `SAKALA_ASSIGNMENT_RECHECK_ROUND_RATE_LIMIT`). `retry_after` is the number of seconds to wait. No check was queued.';

    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Pemeriksaan ulang baru saja dijalankan. Coba lagi sebentar lagi.');
    }

    /** @return array{retry_after: int} */
    public function context(): array
    {
        return ['retry_after' => $this->retryAfter];
    }
}
