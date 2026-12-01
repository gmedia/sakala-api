<?php

declare(strict_types=1);

namespace App\Data\Admin;

use App\Enums\AssignmentParticipantStatus;
use App\Enums\DeploymentFailureCategory;

/** Deadline snapshots added up across classes (ADR-026, slice A6). */
final readonly class AdminAssignmentSnapshotTotalsData
{
    /**
     * @param  array<string, int>  $statusCounts  AssignmentParticipantStatus value => participants, every case present
     * @param  list<array{category: DeploymentFailureCategory, count: int}>  $failureCategories  most frequent first
     */
    public function __construct(
        public int $snapshots,
        public int $suppressedSnapshots,
        public int $classrooms,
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
