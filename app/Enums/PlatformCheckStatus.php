<?php

declare(strict_types=1);

namespace App\Enums;

/** The result of one check of `platform:health` (docs/PLATFORM_HEALTH.md). */
enum PlatformCheckStatus: string
{
    case Ok = 'ok';

    /** The check ran and found something a maintainer should act on. */
    case Problem = 'problem';

    /** The check itself could not run; whether the platform is healthy is unknown. */
    case Error = 'error';

    /** The check does not apply to this installation's configuration. */
    case Skipped = 'skipped';

    public function needsAttention(): bool
    {
        return $this === self::Problem || $this === self::Error;
    }
}
