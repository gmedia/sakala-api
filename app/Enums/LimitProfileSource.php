<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Who attached a workspace's limit profile (ADR-025). The campus sweep only
 * ever detaches a profile it attached itself, so an admin's choice always wins.
 */
enum LimitProfileSource: string
{
    /** An admin attached it (and every profile attached before ADR-025). */
    case Admin = 'admin';

    /** A verified campus email attached the campus profile. */
    case Institution = 'institution';

    /** Joining a class attached the host's seat profile to a class seat (ADR-026). */
    case Classroom = 'classroom';
}
