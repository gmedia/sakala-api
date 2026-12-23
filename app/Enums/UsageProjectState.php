<?php

declare(strict_types=1);

namespace App\Enums;

/** Where a project in a workspace's usage is now. */
enum UsageProjectState: string
{
    /** In the workspace. */
    case Present = 'present';

    /** Deleted, and still named until it is purged. */
    case Deleted = 'deleted';

    /** Purged, or moved to another workspace: only its ID is left here. */
    case Gone = 'gone';
}
