<?php

declare(strict_types=1);

namespace App\Exceptions\Classroom;

use App\Exceptions\Runtime\BuildRateLimitExceededException;
use App\Services\Runtime\PilotRuntimeLimitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The seats of the class already started as many builds in the rolling hour
 * as the class limit allows (ADR-026 §4, §10). Only a deployment that
 * builds counts and is checked; one that reuses the live image is not.
 */
final class ClassroomBuildLimitException extends ClassroomRuleException
{
    public const CODE = 'CLASSROOM_BUILD_LIMIT';

    public const STATUS = 429;

    /** The limit name usage signals record for this rejection. */
    public const LIMIT_NAME = 'max_classroom_builds_per_hour';

    public const CONTEXT = ['limit' => 'integer', 'in_use' => 'integer', 'retry_after' => 'integer'];

    public const DESCRIPTION = 'The seats of the class started `in_use` builds in the last 60 minutes, and `limit` is the class limit of its host (`max_classroom_builds_per_hour`, else `SAKALA_CLASSROOM_DEFAULT_MAX_BUILDS_PER_HOUR`, else 20). Checked after the seat\'s own build limit, only for a class seat. `retry_after` is the number of seconds until the oldest counted build leaves the window, at least 1, also sent as the `Retry-After` header. Nothing was created.';

    private const SECONDS_PER_MINUTE = 60;

    public function __construct(
        public readonly int $limit,
        public readonly int $inUse,
        public readonly int $retryAfter,
    ) {
        parent::__construct(sprintf(
            'Kelas ini sudah menjalankan %d build dalam %d menit terakhir, dan itu batas kelas. Coba deploy %s.',
            $inUse,
            intdiv(PilotRuntimeLimitService::BUILD_RATE_WINDOW_SECONDS, self::SECONDS_PER_MINUTE),
            BuildRateLimitExceededException::retryHintFor($retryAfter),
        ));
    }

    /** @return array{limit: int, in_use: int, retry_after: int} */
    public function context(): array
    {
        return ['limit' => $this->limit, 'in_use' => $this->inUse, 'retry_after' => $this->retryAfter];
    }

    /** The body of every rule, and the same wait as an HTTP `Retry-After` header (seconds). */
    public function render(Request $request): JsonResponse
    {
        return parent::render($request)->header('Retry-After', (string) $this->retryAfter);
    }
}
