<?php

declare(strict_types=1);

namespace App\Exceptions\Abuse;

use RuntimeException;

/** An admin already decided about this project, so the platform leaves the suspension to people. Never reaches a client. */
final class AutomaticSuspensionHeldException extends RuntimeException {}
