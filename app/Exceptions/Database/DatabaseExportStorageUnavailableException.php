<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/** The export bucket does not answer, so a link to it would only open an error page. */
final class DatabaseExportStorageUnavailableException extends DatabaseRuleException
{
    public const CODE = 'DATABASE_EXPORT_STORAGE_UNAVAILABLE';

    public const STATUS = 503;

    public const DESCRIPTION = 'The storage that holds the file does not answer now. Try again in a few minutes; the file is kept until it expires.';

    public function __construct()
    {
        parent::__construct('Penyimpanan berkas ekspor sedang tidak bisa dihubungi. Coba lagi beberapa menit lagi.');
    }
}
