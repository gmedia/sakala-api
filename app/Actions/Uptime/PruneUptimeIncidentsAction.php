<?php

declare(strict_types=1);

namespace App\Actions\Uptime;

use App\Models\ProjectUptimeIncident;
use App\Services\Uptime\UptimePolicy;
use Carbon\CarbonImmutable;

/**
 * Deletes uptime incidents that ended more than
 * UptimePolicy::incidentRetentionDays() ago (uptime:prune, daily). Open
 * incidents are never deleted. Runs whether or not uptime alerts are on: it
 * only removes data past its retention.
 */
final class PruneUptimeIncidentsAction
{
    public function __construct(
        private readonly UptimePolicy $policy,
    ) {}

    /** @return int Incidents deleted. */
    public function handle(): int
    {
        return ProjectUptimeIncident::query()
            ->whereNotNull('ended_at')
            ->where('ended_at', '<', CarbonImmutable::now()->subDays($this->policy->incidentRetentionDays()))
            ->delete();
    }
}
