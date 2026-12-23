<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Which lines of a deployment's log a reader asks for. `build` is the build, the release command, and the deployment's
 * own notices: not what a running container or a scheduled run printed.
 */
enum DeploymentLogSource: string
{
    case Build = 'build';
}
