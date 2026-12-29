<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/** The database's node cannot export: an older agent, or its export bucket or PostgreSQL rule is not ready. */
final class DatabaseExportUnavailableException extends DatabaseRuleException
{
    public const CODE = 'DATABASE_EXPORT_UNAVAILABLE';

    public const STATUS = 409;

    public const DESCRIPTION = 'The server that holds this database cannot export databases now. The operator has to set it up, or it comes back once the server reports again.';

    public function __construct()
    {
        parent::__construct('Server database ini belum bisa membuat ekspor. Coba lagi nanti, atau ikuti panduan mengambil isi database lewat proyek.');
    }
}
