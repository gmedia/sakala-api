<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Classroom\ClassroomRosterImportData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a CSV roster import did (ADR-026). The new invitations are in the
 * roster (`GET .../participants`) with status `invited`.
 *
 * @mixin ClassroomRosterImportData
 *
 * @property ClassroomRosterImportData $resource
 */
final class ClassroomRosterImportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            /** Rows invited; each address gets one invitation email after the request commits. */
            'invited_count' => $this->resource->invited,
            /** Rows already on the roster, left alone. */
            'skipped_count' => $this->resource->skipped,
            /** Rows with a problem, left out. The preview names them. */
            'invalid_count' => $this->resource->invalid,
        ];
    }
}
