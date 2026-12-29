<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

/** Exports of the workspace are closed because of a suspended project. */
final class DatabaseExportsSuspendedException extends DatabaseRuleException
{
    public const CODE = 'DATABASE_EXPORTS_SUSPENDED';

    public const STATUS = 409;

    public const DESCRIPTION = 'Exports and links are closed since a project of this workspace was suspended, also after that project is deleted. Only an admin opens them again.';

    public function __construct()
    {
        parent::__construct('Ekspor ditutup karena ada proyek yang ditangguhkan di workspace ini. Ekspor dibuka lagi setelah penangguhannya dicabut admin.');
    }
}
