<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Support\Formatting\ByteSize;

/** Quotas are stored in MB of 1024 × 1024 bytes; usage is reported in bytes. Text for people: ByteSize. */
final class DatabaseSize
{
    public static function bytesOf(int $megabytes): int
    {
        return $megabytes * ByteSize::BYTES_PER_MEGABYTE;
    }
}
