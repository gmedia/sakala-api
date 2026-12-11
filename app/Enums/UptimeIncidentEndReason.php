<?php

declare(strict_types=1);

namespace App\Enums;

/** How an uptime incident ended. */
enum UptimeIncidentEndReason: string
{
    /** The app answered UptimePolicy::successesBeforeRecovery() checks in a row. */
    case Recovered = 'recovered';
    /** Checking stopped (sleep, stop, deploy, crash, suspension, or no recent checks); no email. */
    case NotMonitored = 'not_monitored';
}
