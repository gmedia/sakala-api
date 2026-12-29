<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/** The export bucket has no room left for one more file of the largest size. */
final class DatabaseExportStorageFullException extends DatabaseRuleException
{
    public const CODE = 'DATABASE_EXPORT_STORAGE_FULL';

    public const STATUS = 409;

    public const DESCRIPTION = 'The space all workspaces share for export files is taken. It frees up as files expire.';

    public function __construct()
    {
        parent::__construct('Ruang untuk berkas ekspor sedang penuh. Database tidak berubah. Coba lagi besok, atau hubungi admin Sakala.');
    }
}
