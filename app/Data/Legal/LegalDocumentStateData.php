<?php

declare(strict_types=1);

namespace App\Data\Legal;

use App\Enums\LegalDocument;
use App\Enums\LegalDocumentStatus;

final readonly class LegalDocumentStateData
{
    /**
     * @param  string  $version  In force now.
     * @param  string|null  $recordedVersion  The last one this account accepted or acknowledged.
     * @param  string|null  $changesSince  The version $changes starts from; null when there is no summary.
     * @param  list<string>  $changes
     */
    public function __construct(
        public LegalDocument $document,
        public LegalDocumentStatus $status,
        public string $version,
        public ?string $recordedVersion,
        public ?string $changesSince,
        public array $changes,
    ) {}
}
