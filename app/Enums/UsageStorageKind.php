<?php

declare(strict_types=1);

namespace App\Enums;

/** What a storage sample of a workspace or node measures, in bytes. */
enum UsageStorageKind: string
{
    case Database = 'database';
    case Bucket = 'bucket';
    case ValkeyUsed = 'valkey_used';

    /** The `maxmemory` the workspace holds, known without a reading of the node. */
    case ValkeyReserved = 'valkey_reserved';
}
