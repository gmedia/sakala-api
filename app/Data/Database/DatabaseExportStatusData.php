<?php

declare(strict_types=1);

namespace App\Data\Database;

use App\Exceptions\Database\DatabaseRuleException;
use App\Models\DatabaseExport;

/** What the Console shows about the exports of one database. */
final readonly class DatabaseExportStatusData
{
    public function __construct(
        /** The newest export of the database, whatever became of it. */
        public ?DatabaseExport $export,
        /** Why a new one would be refused now; null when it would be accepted. */
        public ?DatabaseRuleException $refusal,
        public bool $canRequest,
        public bool $canDelete,
    ) {}
}
