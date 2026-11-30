<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Classroom\ClassroomInviteData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class as anyone holding its link or an invitation sees it, without a
 * session: no ID, no participant, no invited name, address, or student
 * number, nothing about the reader.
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
             * `link` for the class link, `invitation` for the token of an invitation email. Both are accepted
             * the same way.
             *
             * @var 'link'|'invitation'
             */
            'kind' => $this->resource->kind,
            /** When this link or invitation stops working. */
            'expires_at' => $this->resource->expiresAt->toAtomString(),
            /**
             * For an invitation: whether the CSV already gave its student number, which joining keeps instead of a
             * typed one. Ask for a student number only when `asks_student_number` is true and this is not true.
             * Always null for a class link, which cannot tell. Never the number itself.
             */
            'student_number_provided' => $this->resource->studentNumberProvided,
        ];
    }
}
