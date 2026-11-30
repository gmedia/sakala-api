<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A participant's place in a class (ADR-026). Removal and the end of a class
 * add statuses in later releases.
 */
enum ClassroomEnrollmentStatus: string
{
    /**
     * A CSV row mailed an invitation, not yet accepted. Holds a place while
     * `invite_expires_at` is ahead; past it the invitation shows as expired
     * until classrooms:prune-invitations deletes it.
     */
    case Invited = 'invited';

    /** Joined: owns a class seat and counts towards the class's participant limit. */
    case Active = 'active';

    /**
     * Over: the account was deleted, with its seat. The student number, the
     * CSV name and address, and the links to the account and the seat are
     * cleared; the row stays for counts.
     */
    case Ended = 'ended';

    /** @return list<string> Statuses of a participant who joined (participants_count, CLASSROOM_NOT_EMPTY). */
    public static function heldValues(): array
    {
        return [self::Active->value];
    }
}
