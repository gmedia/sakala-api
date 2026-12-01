<?php

declare(strict_types=1);

namespace App\Enums;

/** What "Periksa ulang" did for one participant (ADR-026). */
enum AssignmentCheckOutcome: string
{
    /** A check was queued; its result appears in the participant's checks. */
    case Queued = 'queued';

    /** No request was made; `reason` says why. */
    case Skipped = 'skipped';
}
