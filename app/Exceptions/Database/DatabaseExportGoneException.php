<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use App\Enums\DatabaseExportDeletionReason;
use App\Support\Database\DatabaseExportFailure;

/** The file has expired or was deleted. */
final class DatabaseExportGoneException extends DatabaseRuleException
{
    public const CODE = 'DATABASE_EXPORT_GONE';

    public const STATUS = 410;

    public const DESCRIPTION = 'The file is past its lifetime or was deleted. Ask for a new export.';

    public function __construct(DatabaseExportDeletionReason $reason)
    {
        parent::__construct(DatabaseExportFailure::deletionMessage($reason));
    }
}
