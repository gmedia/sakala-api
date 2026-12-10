<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a class is in its life (ADR-026). classrooms:sweep moves a class to
 * `archived` at `ends_at` (or a teacher ends it early) and to `purged` at
 * `purge_at`; a teacher who moves `ends_at` into the future brings an
 * archived class back to `active`.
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
