<?php

declare(strict_types=1);

namespace App\Data\Learn;

use App\Enums\AssignmentCheckResult;

/** What one check request answered. */
final readonly class AssignmentCheckResultData
{
    public function __construct(
        public AssignmentCheckResult $result,
        public ?int $httpStatus,
        public int $durationMs,
    ) {}
}
