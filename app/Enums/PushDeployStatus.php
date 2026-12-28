<?php

declare(strict_types=1);

namespace App\Enums;

/** How an attempt to deploy a push ended (PushDeployOutcomeData). */
enum PushDeployStatus
{
    case Started;

    /** Over a limit that passes by itself. */
    case Waiting;

    /** Not deployed; people are told why. */
    case Skipped;

    /** The waiting push, its project, or the deployment it was compared with changed meanwhile: decide again. */
    case Changed;
}
