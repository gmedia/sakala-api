<?php

declare(strict_types=1);

namespace App\Enums;

/** Why an export ended as `deleted`, and the `reason` of its audit event. */
enum DatabaseExportDeletionReason: string
{
    /** Past its lifetime. */
    case Expired = 'expired';

    /** An owner or admin deleted it, or stopped it while it ran. */
    case Requested = 'requested';

    /** The workspace asked for a new export: it keeps one file. */
    case Replaced = 'replaced';

    /** Its database was deleted. */
    case DatabaseDeleted = 'database_deleted';

    /** Its database moved to another workspace. */
    case DatabaseMoved = 'database_moved';

    /** `database-exports:delete-all`. */
    case Operator = 'operator';
}
