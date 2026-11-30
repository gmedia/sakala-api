<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Classroom\ClassroomInviteData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class as anyone holding its link sees it, without a session: no ID, no
 * participant, nothing about the reader.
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
            'classroom_name' => $classroom->name,
            /** The name of the team that hosts the class. */
            'host_name' => $this->resource->hostName,
            /** Names of the class's teachers, oldest first. */
            'teacher_names' => $this->resource->teacherNames,
            /** Whether joining asks for a student number (NIM). */
            'asks_student_number' => $classroom->asks_student_number,
            /**
             * When this link stops working.
             *
             * @var string
             */
            'expires_at' => $classroom->join_expires_at?->toAtomString(),
        ];
    }
}
