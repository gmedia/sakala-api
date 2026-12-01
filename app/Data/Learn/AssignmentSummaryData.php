<?php

declare(strict_types=1);

namespace App\Data\Learn;

use App\Enums\AssignmentParticipantStatus;
use App\Enums\DeploymentFailureCategory;

/** The counts of an assignment's summary for staff. */
final readonly class AssignmentSummaryData
{
    /**
     * @param  array<string, int>  $statusCounts  AssignmentParticipantStatus value => participants, every case present
     * @param  list<array{category: DeploymentFailureCategory, count: int}>  $failureCategories  most frequent first
     */
    public function __construct(
        public string $assignmentId,
        public int $participants,
        public array $statusCounts,
        public array $failureCategories,
        public int $submitted,
        public int $late,
    ) {}

    public function count(AssignmentParticipantStatus $status): int
    {
        return $this->statusCounts[$status->value];
    }
}
