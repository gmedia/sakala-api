<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Learn\AssignmentCheckRequestData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What "Periksa ulang" did for one participant: queued a check, or skipped
 * them without any request.
 *
 * @mixin AssignmentCheckRequestData
 *
 * @property AssignmentCheckRequestData $resource
 */
final class AssignmentCheckRequestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'enrollment_id' => $this->resource->enrollmentId,
            /** Null when no project was ever linked. */
            'submission_id' => $this->resource->submissionId,
            'outcome' => $this->resource->outcome,
            /** Why it was skipped; null when queued. */
            'reason' => $this->resource->reason,
        ];
    }
}
