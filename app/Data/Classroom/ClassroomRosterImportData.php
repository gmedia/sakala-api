<?php

declare(strict_types=1);

namespace App\Data\Classroom;

/** What an import did: invitations made and emailed, rows left alone. */
final readonly class ClassroomRosterImportData
{
    public function __construct(
        public int $invited,
        public int $skipped,
        public int $invalid,
    ) {}
}
