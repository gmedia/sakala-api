<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A person's role in a class (ADR-026). Both are `viewer` in every class
 * seat; the class role only decides what they may do on class endpoints.
 */
enum ClassroomStaffRole: string
{
    /** Manages the class: settings, the class link, participants, staff, assignments. */
    case Teacher = 'teacher';

    /** Reads the class and its participants' projects; manages nothing. */
    case Mentor = 'mentor';

    public function managesClassroom(): bool
    {
        return $this === self::Teacher;
    }
}
