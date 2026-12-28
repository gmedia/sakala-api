<?php

declare(strict_types=1);

namespace App\Data\Deployment;

use App\Models\WaitingPush;

/**
 * The waiting push a deployment is for, as it was when it was checked.
 * WaitingPushes::ensureClaimable() refuses the deployment under the project
 * lock when any of it changed since.
 */
final readonly class WaitingPushClaimData
{
    public function __construct(
        public WaitingPush $push,
        /** The project's newest deployment of a branch head that the commit was compared with. */
        public ?string $comparedDeploymentId,
    ) {}
}
