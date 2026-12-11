<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Uptime;

use App\Data\Uptime\ProjectUptimeData;
use App\Enums\UptimeFailureReason;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ProjectUptimeData $resource
 */
final class ProjectUptimeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $uptime = $this->resource;
        $state = $uptime->state;
        $failure = $state?->last_failure_reason;

        return [
            /** `unknown` until enough checks ran, `up`, `down`, or `not_monitored` (see `not_monitored_reason`). */
            'status' => $uptime->status,
            /** Why it is not checked now; null unless `status` is `not_monitored`. */
            'not_monitored_reason' => $uptime->notMonitoredReason,
            /**
             * When the stored status last changed; null before the first check.
             *
             * @var string|null
             */
            'status_since' => $state?->status_since->toISOString(),
            /**
             * The last check taken into account; written at most every 5 minutes while nothing changes.
             *
             * @var string|null
             */
            'last_checked_at' => $state?->last_checked_at->toISOString(),
            /** @var int */
            'consecutive_failures' => $state->consecutive_failures ?? 0,
            /**
             * The last failed check; null before the first one.
             *
             * @var array{reason: UptimeFailureReason, status_code: int|null, checked_at: string|null}|null
             */
            'last_failure' => $state === null || $failure === null ? null : [
                'reason' => $failure,
                'status_code' => $state->last_status_code,
                'checked_at' => $state->last_failure_at?->toISOString(),
            ],
            /** Seconds the app did not answer in the last 7 days, open incident included. */
            'downtime_seconds_7d' => $uptime->downtimeSeconds,
            /** Incidents of the last 7 days, newest first, at most 20. */
            'incidents' => ProjectUptimeIncidentResource::collection($uptime->incidents),
            /** Checks in a row that make an app down, and up again. */
            'policy' => [
                'failures_before_alert' => $uptime->failuresBeforeAlert,
                'successes_before_recovery' => $uptime->successesBeforeRecovery,
            ],
        ];
    }
}
