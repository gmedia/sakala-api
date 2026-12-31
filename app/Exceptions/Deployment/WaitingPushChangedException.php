<?php

declare(strict_types=1);

namespace App\Exceptions\Deployment;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/** The waiting push, its project, or its last deployment changed between the checks and the project lock. Never leaves PushDeployer. */
final class WaitingPushChangedException extends RuntimeException implements ShouldntReport {}
