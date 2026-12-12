<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a node serves a deployment (`deployments.serving_mode`), from the
 * `serving` field of the agent's DeployProject result. Values match
 * `sakala-agent-protocol::ServingMode` (protocol revision 4).
 */
enum ServingMode: string
{
    /** Containers run the deployment, as every deployment did before static sites. */
    case Container = 'container';

    /**
     * The node's router serves the deployment's files from a folder; no
     * container runs. Such a project never sleeps, holds 0 container slots,
     * and has nothing to wake, restart, reconcile, or run a job in.
     */
    case Files = 'files';
}
