<?php

declare(strict_types=1);

namespace App\Data\Institution;

/** What campus verification would give the personal workspace (CampusLoginEmailOffer). */
final readonly class CampusOfferData
{
    public function __construct(
        /** Managed databases, at least one. */
        public int $maxDatabases,
        /** Total size of those databases, in MB, more than zero. */
        public int $maxDatabaseStorageMb,
    ) {}
}
