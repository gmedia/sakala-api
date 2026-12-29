<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/** One export at a time per workspace; the partial unique index decides a race. */
final class DatabaseExportInProgressException extends DatabaseRuleException
{
    public const CODE = 'DATABASE_EXPORT_IN_PROGRESS';

    public const STATUS = 409;

    public const DESCRIPTION = 'An export of this or another database of the workspace is still waiting or running. Safe to retry once it ends.';

    public function __construct()
    {
        parent::__construct('Masih ada ekspor lain yang berjalan di workspace ini. Tunggu sampai selesai, lalu coba lagi.');
    }
}
