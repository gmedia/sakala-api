<?php

declare(strict_types=1);

namespace App\Data\Learn;

use App\Models\ClassroomEnrollment;

/** One participant of an assignment's progress list, for staff. */
final readonly class AssignmentParticipantRowData
{
    public function __construct(
        public ClassroomEnrollment $enrollment,
        public AssignmentProgressData $progress,
    ) {}
}
