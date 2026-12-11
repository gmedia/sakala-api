<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A roster row as staff see it (ADR-026): the stored status, with an
 * invitation past `invite_expires_at` shown as `expired`. Derived on read, so
 * it is exact without waiting for a sweep.
 */
enum ClassroomParticipantState: string
{
    /** Invited by email and the invitation still works. */
    case Invited = 'invited';

    /** Invited by email and the invitation expired; the teacher can send it again. */
    case Expired = 'expired';

    /** Joined, with a class seat. */
    case Active = 'active';

    /** Removed by a teacher; the seat is deleted 14 days later, or when the class is purged if that is sooner. */
    case Removed = 'removed';

    /** The participant's account was deleted, or the class was purged. */
    case Ended = 'ended';
}
