<?php

declare(strict_types=1);

namespace App\Data\Learn;

use App\Models\Assignment;

/** An assignment with the caller's own progress on it. */
final readonly class ParticipantAssignmentData
{
    public function __construct(
        public Assignment $assignment,
        public AssignmentProgressData $progress,
    ) {}
}
