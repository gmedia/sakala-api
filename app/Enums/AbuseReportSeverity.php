<?php

declare(strict_types=1);

namespace App\Enums;

/** How bad an admin or a detector judges a report to be. */
enum AbuseReportSeverity: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';

    /** Anything is worse than a severity nobody gave. */
    public function isWorseThan(?self $other): bool
    {
        return $other === null || $this->rank() > $other->rank();
    }

    private function rank(): int
    {
        return match ($this) {
            self::Low => 1,
            self::Medium => 2,
            self::High => 3,
        };
    }
}
