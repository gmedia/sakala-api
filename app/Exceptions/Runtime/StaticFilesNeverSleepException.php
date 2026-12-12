<?php

declare(strict_types=1);

namespace App\Exceptions\Runtime;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A member asked to wake a project whose active deployment the node serves
 * as files (ServingMode::Files): it runs no container, so it never sleeps and
 * there is nothing to wake. The sleeping page's anonymous wake answers 202
 * instead, like every other project that is not asleep.
 */
final class StaticFilesNeverSleepException extends RuntimeException implements ShouldntReport
{
    public const CODE = 'STATIC_FILES_NEVER_SLEEP';

    public function __construct()
    {
        parent::__construct('Situs statis ini disajikan langsung tanpa container, jadi tidak pernah tidur dan tidak perlu dibangunkan.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => self::CODE,
        ], Response::HTTP_CONFLICT);
    }
}
