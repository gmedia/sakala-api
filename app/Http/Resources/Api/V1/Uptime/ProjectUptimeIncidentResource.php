<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Uptime;

use App\Models\ProjectUptimeIncident;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProjectUptimeIncident
 */
final class ProjectUptimeIncidentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** The active deployment when it started; null once that deployment is deleted. */
            'deployment_id' => $this->deployment_id,
            /**
             * The first failed check.
             *
             * @var string
             */
            'started_at' => $this->started_at->toISOString(),
            /** Null while the app still does not answer. */
            'ended_at' => $this->ended_at?->toISOString(),
            /** Why the check that opened it failed. */
            'reason' => $this->reason,
            /** The status the app answered with, for `http_5xx`. */
            'status_code' => $this->status_code,
            /** `recovered`, `not_monitored` (checking stopped; no email), or null while open. */
            'ended_reason' => $this->ended_reason,
            /** Whether the down email went to at least one recipient. */
            'notified' => $this->notified_at !== null,
        ];
    }
}
