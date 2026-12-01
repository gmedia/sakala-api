<?php

declare(strict_types=1);

namespace App\Data\Learn;

use App\Enums\AssignmentCheckOutcome;
use App\Enums\AssignmentCheckSkipReason;

/** What "Periksa ulang" did for one participant. */
final readonly class AssignmentCheckRequestData
{
    public function __construct(
        public string $enrollmentId,
        public ?string $submissionId,
        public AssignmentCheckOutcome $outcome,
        public ?AssignmentCheckSkipReason $reason = null,
    ) {}
}
