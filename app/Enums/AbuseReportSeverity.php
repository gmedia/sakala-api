<?php

declare(strict_types=1);

namespace App\Enums;

/** How bad an admin, or later a detector, judges a report to be. */
enum AbuseReportSeverity: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
}
