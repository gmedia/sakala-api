<?php

declare(strict_types=1);

namespace App\Enums;

/** State of one WIB day in the metering journal (`usage_days`, docs/USAGE_METERING.md). */
enum UsageDayStatus: string
{
    /** Counted; late data may still change it. */
    case Metered = 'metered';

    /** Counted and final: never written again. */
    case Closed = 'closed';

    /** Cannot be counted any more (nothing was collected, or the sources are pruned). Final, and not the same as zero use. */
    case Missed = 'missed';

    public function isFinal(): bool
    {
        return $this !== self::Metered;
    }
}
