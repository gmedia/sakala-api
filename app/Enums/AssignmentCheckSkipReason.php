<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why "Periksa ulang" made no request for a participant. A check never wakes
 * a project, so anything not running is skipped (ADR-026, design section 6).
 */
enum AssignmentCheckSkipReason: string
{
    /** The project is asleep after being idle; a check would wake it. */
    case Sleeping = 'sleeping';

    /** The project is not running: never deployed, stopped, failed, crashed, deploying, or suspended. */
    case NotRunning = 'not_running';

    /** No project is linked to the assignment yet. */
    case NoProject = 'no_project';

    /** In a round: the project was already checked again within its per-project limit (1 per minute by default). */
    case RateLimited = 'rate_limited';
}
