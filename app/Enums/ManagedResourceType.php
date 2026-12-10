<?php

declare(strict_types=1);

namespace App\Enums;

/** Which kind of managed resource an answer is about. */
enum ManagedResourceType: string
{
    case Database = 'database';
    case Bucket = 'bucket';
    case Valkey = 'valkey';
}
