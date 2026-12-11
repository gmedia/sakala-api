<?php

declare(strict_types=1);

namespace App\Enums;

/** One uptime check: any replica answered below 500 (`up`), or none did (`down`). */
enum UptimeProbeOutcome: string
{
    case Up = 'up';
    case Down = 'down';
}
