<?php

declare(strict_types=1);

namespace App\Enums;

/** Whether a project's app answers its uptime checks (`GET app/projects/{project}/uptime`). */
enum UptimeStatus: string
{
    /** Checks run, but too few for a verdict yet. */
    case Unknown = 'unknown';
    case Up = 'up';
    /** Failed UptimePolicy::failuresBeforeAlert() checks in a row; an incident is open. */
    case Down = 'down';
    /** Not checked now: see UptimeNotMonitoredReason. */
    case NotMonitored = 'not_monitored';
}
