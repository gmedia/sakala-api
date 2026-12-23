<?php

declare(strict_types=1);

namespace App\Enums;

/** What the usage endpoints know about one WIB day (docs/USAGE_METERING.md). Only `closed` and `metered` days have figures. */
enum UsageDayState: string
{
    /** Counted and final. */
    case Closed = 'closed';

    /** Counted; late data may still change it. */
    case Metered = 'metered';

    /** Not counted yet, such as today. */
    case Pending = 'pending';

    /** Can never be counted. Not zero use. */
    case Missed = 'missed';

    /** Before metering began on this installation. Not zero use. */
    case Unavailable = 'unavailable';

    /** Of a project: the day was counted for the workspace the project was moved out of. */
    case Moved = 'moved';

    public function isCounted(): bool
    {
        return $this === self::Closed || $this === self::Metered;
    }

    /** Whether the answer can still change. */
    public function isOpen(): bool
    {
        return $this === self::Metered || $this === self::Pending;
    }
}
