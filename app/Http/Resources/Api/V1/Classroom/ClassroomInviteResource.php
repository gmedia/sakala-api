<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Classroom\ClassroomInviteData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class as the holder of its link sees it before joining. Nothing about
 * other participants.
 *
 * @mixin ClassroomInviteData
 *
 * @property ClassroomInviteData $resource
 */
final class ClassroomInviteResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $classroom = $this->resource->classroom;

        return [
            'classroom' => [
                'id' => $classroom->id,
                'name' => $classroom->name,
                'ends_at' => $classroom->ends_at->toAtomString(),
                /** Whether joining asks for a student number (NIM). */
                'asks_student_number' => $classroom->asks_student_number,
            ],
            /** The name of the team that hosts the class. */
            'host_name' => $this->resource->hostName,
            /** Names of the class's teachers, oldest first. */
            'teacher_names' => $this->resource->teacherNames,
            /** The caller's class seat when already a participant; null otherwise. */
            'seat_workspace_id' => $this->resource->seatWorkspaceId,
            /** Whether joining would succeed now. */
            'can_join' => $this->resource->joinErrorCode === null,
            /**
             * The code joining would answer now, or null when it would succeed. Joining checks again.
             *
             * @var 'EMAIL_VERIFICATION_REQUIRED'|'CLASSROOM_ARCHIVED'|'CLASSROOM_ALREADY_JOINED'|'CLASSROOM_FULL'|null
             */
            'join_error_code' => $this->resource->joinErrorCode,
        ];
    }
}
