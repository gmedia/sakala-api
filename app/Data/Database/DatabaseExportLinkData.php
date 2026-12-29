<?php

declare(strict_types=1);

namespace App\Data\Database;

use App\Models\DatabaseExport;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/** A download link on its way to the owner who asked for it. Never logged, stored, or queued. */
final readonly class DatabaseExportLinkData
{
    public function __construct(
        #[SensitiveParameter]
        public string $url,
        public CarbonImmutable $expiresAt,
        public string $filename,
        public DatabaseExport $export,
    ) {}
}
