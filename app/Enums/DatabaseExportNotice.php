<?php

declare(strict_types=1);

namespace App\Enums;

/** What DatabaseExportNotification tells the owners of a workspace. */
enum DatabaseExportNotice: string
{
    /** Someone asked for a file with the contents of a database. */
    case Requested = 'requested';

    /** Someone took the first download link to it. */
    case LinkIssued = 'link_issued';
}
