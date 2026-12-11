<?php

declare(strict_types=1);

namespace App\Data\Uptime;

use App\Enums\UptimeNotMonitoredReason;
use App\Enums\UptimeStatus;
use App\Models\ProjectUptimeIncident;
use App\Models\ProjectUptimeState;
use Illuminate\Support\Collection;

/** A project's uptime as `GET app/projects/{project}/uptime` shows it. */
final readonly class ProjectUptimeData
{
    /**
     * @param  Collection<int, ProjectUptimeIncident>  $incidents  The last UptimePolicy::INCIDENT_WINDOW_DAYS, newest first.
     */
    public function __construct(
        public UptimeStatus $status,
        public ?UptimeNotMonitoredReason $notMonitoredReason,
        public ?ProjectUptimeState $state,
        public int $downtimeSeconds,
        public Collection $incidents,
        public int $failuresBeforeAlert,
        public int $successesBeforeRecovery,
    ) {}
}
