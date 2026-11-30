<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A participant's place in a class (ADR-026). Roster invitations and
 * removal add statuses in later releases.
 */
enum ClassroomEnrollmentStatus: string
{
    /** Joined: owns a class seat and counts towards the class's participant limit. */
    case Active = 'active';

    /**
     * Over: the account was deleted, with its seat. The student number and the
     * links to the account and the seat are cleared; the row stays for counts.
     */
    case Ended = 'ended';

    /** @return list<string> Statuses that count towards `max_classroom_participants`. */
    public static function heldValues(): array
    {
        return [self::Active->value];
    }
}
