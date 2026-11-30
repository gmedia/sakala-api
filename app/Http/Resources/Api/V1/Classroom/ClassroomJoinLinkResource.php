<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Classroom\ClassroomJoinLinkData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ClassroomJoinLinkData
 *
 * @property ClassroomJoinLinkData $resource
 */
final class ClassroomJoinLinkResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'classroom_id' => $this->resource->classroom_id,
            /**
             * The class link token, 43 characters of base64url. Shown only in this response: the API keeps its
             * hash. The Console builds `/kelas/gabung/{token}` from it.
             */
            'token' => $this->resource->token,
            /** When the link stops working: 14 days from now. */
            'expires_at' => $this->resource->expires_at->toAtomString(),
        ];
    }
}
