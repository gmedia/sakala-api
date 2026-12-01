<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Models\AssignmentCheck;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One check of an assignment: what GET <project URL><check_path> answered.
 * A technical state, never a grade.
 *
 * @mixin AssignmentCheck
 *
 * @property AssignmentCheck $resource
 */
final class AssignmentCheckResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $check = $this->resource;

        return [
            'id' => $check->id,
            /** The deployment serving the project when the check ran; null once that deployment is deleted. */
            'deployment_id' => $check->deployment_id,
            'trigger' => $check->trigger,
            'result' => $check->result,
            /** The HTTP status answered, a redirect included (redirects are not followed); null when unreachable. */
            'http_status' => $check->http_status,
            /** How long the request took, in milliseconds. */
            'duration_ms' => $check->duration_ms,
            'checked_at' => $check->checked_at->toAtomString(),
        ];
    }
}
