<?php

declare(strict_types=1);

namespace App\Enums;

/** What importing a CSV roster row does (ADR-026). */
enum ClassroomRosterRowStatus: string
{
    /** Valid and new: importing invites it. */
    case Ready = 'ready';

    /** Already on the class roster: importing leaves it alone. */
    case Skipped = 'skipped';

    /** Has a problem in `issues`: importing leaves it out. */
    case Invalid = 'invalid';
}
