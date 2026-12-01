<?php

declare(strict_types=1);

namespace App\Services\Learn;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Invitation emails counted by ClassroomInviteThrottle for one request. The
 * counters go up inside the transaction, so a second import of the same
 * class, waiting on the class row lock, sees them at once; when the
 * transaction does not commit, release() takes them back, so an import that
 * failed uses up nothing.
 */
final class ClassroomInviteReservation
{
    private bool $released = false;

    /** @param list<array{0: string, 1: int}> $counted key => amount */
    public function __construct(
        private readonly array $counted,
        private readonly int $decaySeconds,
    ) {}

    public static function none(): self
    {
        return new self([], 0);
    }

    public function release(): void
    {
        if ($this->released) {
            return;
        }

        $this->released = true;

        foreach ($this->counted as [$key, $amount]) {
            RateLimiter::decrement($key, $this->decaySeconds, $amount);
        }
    }
}
