<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Enums\AssignmentParticipantStatus as Status;
use App\Models\AssignmentSnapshot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * How a class stood on an assignment once its deadline passed (ADR-026, slice A6). The same counts as
 * AssignmentSummaryResource, frozen shortly after `due_at`. Counts only: no participant, account, or student
 * number is ever part of it, and a class under 5 participants keeps only its participant count (`suppressed`).
 *
 * @mixin AssignmentSnapshot
 *
 * @property AssignmentSnapshot $resource
 */
final class AssignmentSnapshotResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $snapshot = $this->resource;

        return [
            'id' => $snapshot->id,
            /** Null once the assignment is deleted; the snapshot stays. */
            'assignment_id' => $snapshot->assignment_id,
            /** Null once the class is deleted; the snapshot stays. */
            'classroom_id' => $snapshot->classroom_id,
            /** Null once the host team is deleted. */
            'host_workspace_id' => $snapshot->host_workspace_id,
            /** The class name when the snapshot was taken. */
            'classroom_name' => $snapshot->classroom_name,
            /** The assignment title when the snapshot was taken. */
            'assignment_title' => $snapshot->assignment_title,
            /** The deadline this snapshot is for. A deadline moved later gets its own snapshot. */
            'due_at' => $snapshot->due_at->toAtomString(),
            /** When the counts were taken: the first sweep after `due_at`, normally within a minute. */
            'taken_at' => $snapshot->taken_at->toAtomString(),
            /** Active participants of the class then. */
            'participants_count' => $snapshot->participants_count,
            /**
             * True when the class had fewer than 5 active participants: only `participants_count` was stored, and
             * `counts`, `failure_categories`, `submitted_count`, and `late_count` are null, because in a class that
             * small each count points at a person.
             */
            'suppressed' => $snapshot->suppressed,
            /**
             * Participants per derived status then; the values add up to `participants_count`. Every status the API
             * knows is present; one added after the snapshot was taken reads 0. Null when `suppressed`.
             */
            'counts' => $snapshot->suppressed ? null : [
                'not_started' => $snapshot->count(Status::NotStarted),
                'moved' => $snapshot->count(Status::Moved),
                'in_progress' => $snapshot->count(Status::InProgress),
                'failed' => $snapshot->count(Status::Failed),
                'unchecked' => $snapshot->count(Status::Unchecked),
                'unhealthy' => $snapshot->count(Status::Unhealthy),
                'healthy' => $snapshot->count(Status::Healthy),
            ],
            /**
             * Failure categories of participants in `failed`, most frequent first; categories nobody hit are left
             * out. Null when `suppressed`.
             */
            'failure_categories' => $snapshot->suppressed ? null : $snapshot->failureCategoryList(),
            /** Participants who had pressed "Kumpulkan"; null when `suppressed`. */
            'submitted_count' => $snapshot->submitted_count,
            /** Of those, how many after `due_at`; null when `suppressed`. */
            'late_count' => $snapshot->late_count,
        ];
    }
}
