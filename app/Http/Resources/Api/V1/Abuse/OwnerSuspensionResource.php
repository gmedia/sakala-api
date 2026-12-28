<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Abuse;

use App\Data\Abuse\OwnerSuspensionData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property OwnerSuspensionData $resource */
final class OwnerSuspensionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'project_id' => $this->resource->project->id,
            'slug' => $this->resource->project->slug,
            'outcome' => $this->resource->outcome,
        ];
    }
}
