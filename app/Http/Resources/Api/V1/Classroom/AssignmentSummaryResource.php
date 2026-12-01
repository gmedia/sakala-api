<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Learn\AssignmentSummaryData;
use App\Enums\AssignmentParticipantStatus as Status;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An assignment at a glance for staff: how many active participants are in
 * each status, and the most frequent failure categories.
 *
 * @mixin AssignmentSummaryData
 *
 * @property AssignmentSummaryData $resource
 */
final class AssignmentSummaryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $summary = $this->resource;

        return [
            'assignment_id' => $summary->assignmentId,
            /** Active participants of the class. */
            'participants_count' => $summary->participants,
            /** Participants per status; the seven add up to `participants_count`. */
            'counts' => [
                'not_started' => $summary->count(Status::NotStarted),
                'moved' => $summary->count(Status::Moved),
                'in_progress' => $summary->count(Status::InProgress),
                'failed' => $summary->count(Status::Failed),
                'unchecked' => $summary->count(Status::Unchecked),
                'unhealthy' => $summary->count(Status::Unhealthy),
                'healthy' => $summary->count(Status::Healthy),
            ],
            /**
             * Failure categories of participants in `failed`, most frequent first (ties in the enum's order);
             * categories nobody hit are left out. A failed check is `counts.unhealthy`, not a category here.
             */
            'failure_categories' => $summary->failureCategories,
            /** Participants who pressed "Kumpulkan". */
            'submitted_count' => $summary->submitted,
            /** Of those, how many after `due_at`. */
            'late_count' => $summary->late,
        ];
    }
}
