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
 * - per address, SAKALA_CLASSROOM_INVITE_EMAILS_PER_ADDRESS_PER_DAY (3), on
 *   every email: an import, a resend, and an import after a revoke all count
 *   towards the same address.
 *
 * A batch is all or nothing: an import that would pass any limit, for any of
 * its addresses, sends nothing and answers CLASSROOM_INVITE_RATE_LIMITED
 * with how many of its emails could go out now. Callers hold the class row lock, so the per-class count
 * is exact; two classes importing at the same moment can pass the
 * installation total by at most one batch. The counters go up when the
 * check passes; the caller releases the reservation when its transaction
 * does not commit. Addresses are counted by their SHA-256, never stored in
 * the cache as text.
 */
final class ClassroomInviteThrottle
{
    private const DAY = 86400;

    public function __construct(
        private readonly ClassroomRules $rules,
    ) {}

    /**
     * Counts one email to each address for the class, or throws before
     * anything is counted.
     *
     * @param  list<string>  $addresses  Lower-cased, one per email.
     *
     * @throws ClassroomInviteRateLimitedException
     */
    public function attempt(Classroom $classroom, array $addresses): ClassroomInviteReservation
    {
        $count = count($addresses);

        if ($count === 0) {
            return ClassroomInviteReservation::none();
        }

        $shared = [
            ['classroom-invite:class:'.$classroom->id, $this->rules->invitationEmailsPerClassPerDay(), $count],
            ['classroom-invite:all', $this->rules->invitationEmailsPerDay(), $count],
        ];
        $perAddress = array_map(
            fn (string $address): array => ['classroom-invite:address:'.hash('sha256', $address), $this->rules->invitationEmailsPerAddressPerDay(), 1],
            array_values(array_unique($addresses)),
        );

        $remaining = PHP_INT_MAX;
        $wait = 0;

        foreach ($shared as [$key, $max, $amount]) {
            $left = RateLimiter::remaining($key, $max);
            $remaining = min($remaining, $left);

            if ($left < $amount) {
                $wait = max($wait, 1, RateLimiter::availableIn($key));
            }
        }

        $openAddresses = 0;

        foreach ($perAddress as [$key, $max, $amount]) {
            if (RateLimiter::remaining($key, $max) < $amount) {
                $wait = max($wait, 1, RateLimiter::availableIn($key));
            } else {
                $openAddresses++;
            }
        }

        if ($wait > 0) {
            // How many of these emails could go out now: the class and
            // installation room, and only to addresses below their own limit.
            throw new ClassroomInviteRateLimitedException($wait, max(0, min($remaining, $openAddresses)));
        }

        $counted = [];

        foreach ([...$shared, ...$perAddress] as [$key, , $amount]) {
            RateLimiter::increment($key, self::DAY, $amount);
            $counted[] = [$key, $amount];
        }

        return new ClassroomInviteReservation($counted, self::DAY);
    }
}
