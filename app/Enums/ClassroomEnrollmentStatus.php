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

    /** @return list<string> Statuses that count towards `max_classroom_participants`. */
    public static function heldValues(): array
    {
        return [self::Active->value];
    }
}
