<?php

declare(strict_types=1);

namespace App\Enums;

/** What happened to an attached resource since the active deployment (`pending_changes.resources[].change`). */
enum PendingResourceChange: string
{
    /** Attached after the active deployment was created. */
    case Attached = 'attached';

    /** Detached since: the running deployment still has its variables. */
    case Detached = 'detached';

    /** Another resource of the same type is attached now. */
    case Replaced = 'replaced';

    /** The same resource hands over other credentials or another address: a rotated password or key, a moved Valkey store. */
    case Updated = 'updated';
}
