<?php

declare(strict_types=1);

namespace App\Data\Classroom;

/** What one run of `classrooms:sweep` did (ADR-026, slice A5). */
final class ClassroomSweepData
{
    /** Classes whose participants were told the class ends in 7 days. */
    public int $endReminded = 0;

    /** Classes that became `archived`. */
    public int $archived = 0;

    /** Classes whose participants were told their seats are deleted in 14 or 3 days. */
    public int $purgeReminded = 0;

    /** Classes that became `purged`. */
    public int $purged = 0;

    /** Seats deleted: those of purged classes and those of participants removed 14 days ago. */
    public int $seatsDeleted = 0;

    /** Whether SAKALA_CLASSROOM_PURGE_PAUSED kept the purge and seat deletion from running. */
    public bool $purgePaused = false;

    /** Steps that failed and wait for the next run (reported). */
    public int $failed = 0;
}
