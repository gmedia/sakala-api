<?php

declare(strict_types=1);

namespace App\Enums;

/** What a waiting push (WaitingPush) waits for. Both pass by themselves; whatever needs a person is skipped instead. */
enum WaitingPushReason: string
{
    /** The project or its workspace already runs as many deployments as it may at the same time. */
    case ActiveDeploymentLimit = 'active_deployment_limit';

    /** The workspace, or the class of a class seat, reached its builds per hour. */
    case BuildRateLimit = 'build_rate_limit';
}
