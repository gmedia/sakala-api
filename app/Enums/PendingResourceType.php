<?php

declare(strict_types=1);

namespace App\Enums;

/** The managed resource a pending change is about (`pending_changes.resources[].type` of ProjectResource). */
enum PendingResourceType: string
{
    case Database = 'database';

    case Bucket = 'bucket';

    /** Only while SAKALA_VALKEY_ENABLED is on (ADR-023). */
    case Valkey = 'valkey';
}
