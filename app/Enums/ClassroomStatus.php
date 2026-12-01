<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a class is in its life (ADR-026). Only `active` is set so far; the
 * end-of-class sweep that moves a class on arrives in a later release.
 */
enum ClassroomStatus: string
{
    /** Running: participants join, deploy, and hand in. */
    case Active = 'active';

    /** Ended: projects sleep, nothing new is deployed, data waits for `purge_at`. */
    case Archived = 'archived';

    /** Participant data removed; only the class row and aggregate numbers remain. */
    case Purged = 'purged';

    /** @return list<string> Statuses that count towards a host's `max_classrooms`. */
    public static function heldValues(): array
    {
        return [self::Active->value, self::Archived->value];
    }
}
