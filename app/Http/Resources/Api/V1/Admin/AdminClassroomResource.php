<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Admin;

use App\Http\Resources\Api\V1\Classroom\ClassroomStaffResource;
use App\Models\Classroom;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class as admins see it (ADR-026, slice A6): its host, its staff, and counts. No participant, student number,
 * or roster address is part of it. Loaded through AdminClassroomDetails.
 *
 * @mixin Classroom
 *
 * @property Classroom $resource
 */
final class AdminClassroomResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $classroom = $this->resource;
        $host = $classroom->host;

        return [
            'id' => $classroom->id,
            'name' => $classroom->name,
            /** The stored status. A class past `ends_at` stays `active` until the end-of-class sweep moves it on. */
            'status' => $classroom->status->value,
            /** True once the class is over: not `active`, or past `ends_at`. */
            'has_ended' => $classroom->hasEnded(),
            'ends_at' => $classroom->ends_at->toAtomString(),
            /** When an admin ended the class; its teachers cannot move `ends_at` until an admin reopens it. Null otherwise. */
            'ended_by_admin_at' => $classroom->ended_by_admin_at?->toAtomString(),
            /** Days participant data is kept after the class ends (7 to 90). */
            'archive_days' => $classroom->archive_days,
            /** When participant data is deleted; null until the end-of-class sweep sets it. */
            'purge_at' => $classroom->purge_at?->toAtomString(),
            'asks_student_number' => $classroom->asks_student_number,
            'created_at' => $classroom->created_at?->toAtomString(),
            /** The team the class belongs to. A host with classes cannot be deleted. */
            'host' => [
                'id' => $classroom->host_workspace_id,
                'name' => (string) $host?->name,
                'slug' => (string) $host?->slug,
            ],
            /** Active participants. */
            'participants_count' => (int) $classroom->participants_count,
            /** Live invitations from a CSV roster. */
            'invitations_count' => (int) $classroom->invitations_count,
            /** Assignments of the class. */
            'assignments_count' => (int) $classroom->getAttribute('assignments_count'),
            /** Deadline snapshots of the class, including those of assignments deleted since. */
            'snapshots_count' => (int) $classroom->getAttribute('snapshots_count'),
            /** Teachers first, then mentors, longest-serving first. An empty list, or no `teacher`, means nobody manages the class. */
            'staff' => ClassroomStaffResource::collection($classroom->staff),
        ];
    }
}
