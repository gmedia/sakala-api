<?php

declare(strict_types=1);

namespace App\Enums;

/** What "suspend all projects of this owner" did to one project. */
enum OwnerSuspensionOutcome: string
{
    case Suspended = 'suspended';

    /** It was suspended before; its reason stays as it was. */
    case AlreadySuspended = 'already_suspended';

    /** Not suspended: a stop or sleep is still running, or it was deleted meanwhile. Send the request again. */
    case Failed = 'failed';
}
