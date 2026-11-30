<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

/**
 * Sending the invitation emails would pass a daily email limit of the class,
 * of the installation, or of the address (ADR-026, design section 5).
 */
final class ClassroomInviteRateLimitedException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_INVITE_RATE_LIMITED';

    public const STATUS = 429;

    public const CONTEXT = ['retry_after' => 'integer', 'remaining' => 'integer'];

    public const DESCRIPTION = 'The invitation emails would pass a daily limit: per class, for the whole installation, or per address (imports and resends together). `remaining` is how many emails of this request could go out now (0 or more): within the class and installation limits, and only to addresses below their own limit. `retry_after` is the number of seconds until the limit that was reached starts over. Nothing was invited or sent.';

    public function __construct(
        public readonly int $retryAfter,
        public readonly int $remaining,
    ) {
        parent::__construct('Batas email undangan kelas hari ini tercapai. Coba lagi nanti, atau undang lebih sedikit peserta sekaligus.');
    }

    /** @return array{retry_after: int, remaining: int} */
    public function context(): array
    {
        return ['retry_after' => $this->retryAfter, 'remaining' => $this->remaining];
    }
}
