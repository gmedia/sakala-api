<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Learn\AssignmentParticipantRowData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One active participant of an assignment's progress list, for the class's
 * teachers and mentors. Never the account's email address.
 *
 * @mixin AssignmentParticipantRowData
 *
 * @property AssignmentParticipantRowData $resource
 */
final class AssignmentParticipantResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $enrollment = $this->resource->enrollment;
        $user = $enrollment->user;

        return [
            /** The enrollment ID: `enrollment_id` of "Periksa ulang" and of the participant's checks. */
            'enrollment_id' => $enrollment->id,
            /** The participant's class seat, to open their project, deployments, and logs as a viewer. */
            'seat_workspace_id' => $enrollment->seat_workspace_id,
            /** The participant's account: `id`, `name`, `username`. Never an email address. */
            'account' => $user === null ? null : [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
            ],
            /** The student number (NIM); null when the class does not ask for one. */
            'student_number' => $enrollment->classroom?->asks_student_number === true ? $enrollment->student_number : null,
            'progress' => new AssignmentProgressResource($this->resource->progress),
        ];
    }
}
