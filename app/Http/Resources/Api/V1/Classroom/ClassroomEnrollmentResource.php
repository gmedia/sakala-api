<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Models\ClassroomEnrollment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The caller's own enrollment, right after joining.
 *
 * @mixin ClassroomEnrollment
 *
 * @property ClassroomEnrollment $resource
 */
final class ClassroomEnrollmentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $seat = $this->resource->seatWorkspace;

        return [
            'id' => $this->resource->id,
            'classroom_id' => $this->resource->classroom_id,
            /** `active` right after joining; `ended` once the participant's account is deleted. */
            'status' => $this->resource->status->value,
            /** How the participant joined: `link`. */
            'source' => $this->resource->source->value,
            /** The student number given on joining; null when the class does not ask for one. */
            'student_number' => $this->resource->student_number,
            'joined_at' => $this->resource->joined_at?->toAtomString(),
            /**
             * The participant's class seat: a workspace of type `class_seat` they own, with the class staff as
             * viewers. It also appears in `GET app/workspaces`.
             *
             * @var array{id: string, name: string, slug: string, type: 'class_seat'}|null
             */
            'seat_workspace' => $seat === null ? null : [
                'id' => $seat->id,
                'name' => $seat->name,
                'slug' => $seat->slug,
                'type' => $seat->type->value,
            ],
        ];
    }
}
