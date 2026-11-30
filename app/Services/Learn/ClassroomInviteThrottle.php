<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Exceptions\Classroom\ClassroomInviteRateLimitedException;
use App\Models\Classroom;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Daily limits on class invitation emails (ADR-026, design section 5), kept
 * apart from the email quota password resets share:
 *
 * - per class, SAKALA_CLASSROOM_INVITE_EMAILS_PER_CLASS_PER_DAY (200);
 * - for the whole installation, SAKALA_CLASSROOM_INVITE_EMAILS_PER_DAY (300);
 * - per address, SAKALA_CLASSROOM_INVITE_EMAILS_PER_ADDRESS_PER_DAY (3), only
 *   when sending again: an import mails each address once, and the partial
 *   unique index keeps one invitation per address per class.
 *
 * A batch is all or nothing: an import that would pass a limit sends nothing
 * and answers CLASSROOM_INVITE_RATE_LIMITED with what is left. Callers hold
 * the class row lock, so the per-class count is exact; two classes importing
 * at the same moment can pass the installation total by at most one batch.
 * Addresses are counted by their SHA-256, never stored in the cache as text.
 */
final class ClassroomInviteThrottle
{
    private const DAY = 86400;

    public function __construct(
        private readonly ClassroomRules $rules,
    ) {}

    /**
     * Counts $count emails for the class, or throws before anything is counted.
     *
     * @throws ClassroomInviteRateLimitedException
     */
    public function attemptBatch(Classroom $classroom, int $count): void
    {
        if ($count <= 0) {
            return;
        }

        $this->attempt($this->sharedLimits($classroom), $count);
    }

    /**
     * Counts one email to $address for the class, or throws.
     *
     * @throws ClassroomInviteRateLimitedException
     */
    public function attemptOne(Classroom $classroom, string $address): void
    {
        $this->attempt([
            ...$this->sharedLimits($classroom),
            ['classroom-invite:address:'.hash('sha256', $address), $this->rules->invitationEmailsPerAddressPerDay()],
        ], 1);
    }

    /** @return list<array{0: string, 1: int}> */
    private function sharedLimits(Classroom $classroom): array
    {
        return [
            ['classroom-invite:class:'.$classroom->id, $this->rules->invitationEmailsPerClassPerDay()],
            ['classroom-invite:all', $this->rules->invitationEmailsPerDay()],
        ];
    }

    /** @param list<array{0: string, 1: int}> $limits */
    private function attempt(array $limits, int $count): void
    {
        $remaining = PHP_INT_MAX;
        $wait = 0;

        foreach ($limits as [$key, $max]) {
            $left = RateLimiter::remaining($key, $max);
            $remaining = min($remaining, $left);

            if ($left < $count) {
                $wait = max($wait, 1, RateLimiter::availableIn($key));
            }
        }

        if ($wait > 0) {
            throw new ClassroomInviteRateLimitedException($wait, max(0, $remaining));
        }

        foreach ($limits as [$key]) {
            RateLimiter::increment($key, self::DAY, $count);
        }
    }
}
