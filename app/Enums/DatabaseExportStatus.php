<?php

declare(strict_types=1);

namespace App\Enums;

/** Lifecycle of one database export (docs/DATABASE.md, "Ekspor isi database"). */
enum DatabaseExportStatus: string
{
    /** Its ExportDatabase waits for the database's node. */
    case Queued = 'queued';

    /** The node has claimed it and is dumping or uploading. */
    case Running = 'running';

    /** The whole file is in the export bucket. */
    case Ready = 'ready';

    case Failed = 'failed';

    /** Expired, replaced, or deleted; `deletion_reason` says which. */
    case Deleted = 'deleted';

    /** @return list<self> */
    public static function openCases(): array
    {
        return [self::Queued, self::Running];
    }

    public function isOpen(): bool
    {
        return in_array($this, self::openCases(), true);
    }
}
