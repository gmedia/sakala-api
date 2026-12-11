<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Project;

use App\Data\Deployment\RuntimeLogSearchResultData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property RuntimeLogSearchResultData $resource
 */
final class RuntimeLogSearchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $result = $this->resource;

        return [
            'data' => RuntimeLogLineResource::collection($result->lines->items()),
            'meta' => [
                'per_page' => $result->lines->perPage(),
                /**
                 * Pass as `cursor`, with the same filters, for the next (older) page; `null` on the last page.
                 *
                 * @var string|null
                 */
                'next_cursor' => $result->lines->nextCursor()?->encode(),
                /** The window searched, after defaults and clamping: `recorded_at >= since` and `< until`. */
                'window' => [
                    /** @var string */
                    'since' => $result->window->since->toISOString(),
                    /** @var string */
                    'until' => $result->window->until->toISOString(),
                ],
                /** Days runtime lines are kept. */
                'retention_days' => $result->retentionDays,
                /** The project's runtime log budget for the current UTC day. */
                'today' => [
                    /** The UTC day, `YYYY-MM-DD`; it starts at 07.00 WIB. */
                    'day' => $result->day,
                    'limit_bytes' => $result->limitBytes,
                    'used_bytes' => $result->usedBytes,
                    /** Lines acknowledged but not stored because the budget was reached. */
                    'dropped_lines' => $result->droppedLines,
                ],
            ],
        ];
    }
}
