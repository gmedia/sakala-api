<?php

declare(strict_types=1);

namespace App\Data\Database;

/** What one run of `database-exports:sweep` did. */
final readonly class DatabaseExportSweepData
{
    public function __construct(
        /** Exports that reached the end of their lifetime. */
        public int $expired,
        /** Objects deleted from the bucket. */
        public int $objectsDeleted,
        /** Rows of files long gone. */
        public int $pruned,
    ) {}
}
