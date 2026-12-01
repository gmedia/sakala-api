<?php

declare(strict_types=1);

namespace App\Enums;

/** What started an assignment check (ADR-026). */
enum AssignmentCheckTrigger: string
{
    /** A deployment of the linked project succeeded. */
    case Deploy = 'deploy';

    /** A teacher or mentor asked to check again ("Periksa ulang"). */
    case Manual = 'manual';
}
