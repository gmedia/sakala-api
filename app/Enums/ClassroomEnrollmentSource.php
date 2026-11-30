<?php

declare(strict_types=1);

namespace App\Enums;

/** How a participant came into a class (ADR-026). CSV rosters and LTI follow later. */
enum ClassroomEnrollmentSource: string
{
    /** Joined through the class link. */
    case Link = 'link';
}
