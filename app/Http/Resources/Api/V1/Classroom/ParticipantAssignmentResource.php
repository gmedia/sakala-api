<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Learn\ParticipantAssignmentData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An assignment of the caller's class with the caller's own progress on it.
 *
 * @mixin ParticipantAssignmentData
 *
 * @property ParticipantAssignmentData $resource
 */
final class ParticipantAssignmentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'assignment' => new AssignmentResource($this->resource->assignment),
            'progress' => new AssignmentProgressResource($this->resource->progress),
        ];
    }
}
