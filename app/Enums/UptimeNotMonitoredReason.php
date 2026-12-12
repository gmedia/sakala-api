<?php

declare(strict_types=1);

namespace App\Enums;

/** Why a project's app is not checked now, derived when it is read. */
enum UptimeNotMonitoredReason: string
{
    case Sleeping = 'sleeping';
    /** Stopped by its owner, crashed, failed, or never deployed: nothing runs to check. */
    case Stopped = 'stopped';
    /** A deployment of the project is in progress. */
    case Deploying = 'deploying';
    case Suspended = 'suspended';
    /**
     * The node serves the active deployment as a static site without a
     * container (ServingMode::Files); probes cover containers only (v1).
     */
    case StaticFiles = 'static_files';
    /** The node serving it does not advertise the `workload-probes` capability. */
    case NodeUnsupported = 'node_unsupported';
    /** The node sent no check for UptimePolicy::staleAfterSeconds(). */
    case NoRecentChecks = 'no_recent_checks';
}
