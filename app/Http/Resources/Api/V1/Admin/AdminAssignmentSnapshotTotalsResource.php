<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Admin;

use App\Data\Admin\AdminAssignmentSnapshotTotalsData;
use App\Enums\AssignmentParticipantStatus as Status;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Deadline snapshots added up across classes (ADR-026, slice A6), suppressed ones left out: a class under 5
 * participants stored no counts. A participant counts once per snapshot: one person in a class with three
 * assignments counts three times. The pilot metric "healthy before the deadline" is
 * `counts.healthy` over `participants_count`.
 *
 * @property AdminAssignmentSnapshotTotalsData $resource
 */
final class AdminAssignmentSnapshotTotalsResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $totals = $this->resource;

        return [
            /** Snapshots matched by the filters and added up here (not suppressed). */
            'snapshots_count' => $totals->snapshots,
            /** Snapshots matched by the filters but left out because they are suppressed (fewer than 5 participants). */
            'suppressed_snapshots_count' => $totals->suppressedSnapshots,
            /** Distinct classes among the added-up snapshots that still exist; a deleted class's snapshots are in the other totals. */
            'classrooms_count' => $totals->classrooms,
            /** Participants summed over the snapshots. */
            'participants_count' => $totals->participants,
            /** Participants per derived status, summed; the values add up to `participants_count`. */
            'counts' => [
                'not_started' => $totals->count(Status::NotStarted),
                'moved' => $totals->count(Status::Moved),
                'in_progress' => $totals->count(Status::InProgress),
                'failed' => $totals->count(Status::Failed),
                'unchecked' => $totals->count(Status::Unchecked),
                'unhealthy' => $totals->count(Status::Unhealthy),
                'healthy' => $totals->count(Status::Healthy),
            ],
            /** Failure categories summed, most frequent first; categories nobody hit are left out. */
            'failure_categories' => $totals->failureCategories,
            'submitted_count' => $totals->submitted,
            'late_count' => $totals->late,
        ];
    }
}
