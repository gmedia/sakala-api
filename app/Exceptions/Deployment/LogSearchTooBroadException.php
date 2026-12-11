<?php

declare(strict_types=1);

namespace App\Exceptions\Deployment;

use App\Services\Deployment\RuntimeLogPolicy;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A runtime log search ran longer than its statement timeout
 * (`SAKALA_LOG_SEARCH_TIMEOUT_MS`). The user can narrow it; nothing is
 * broken, so it is not reported.
 */
final class LogSearchTooBroadException extends RuntimeException implements ShouldntReport
{
    public const CODE = 'LOG_SEARCH_TOO_BROAD';

    /** SQLSTATE of a statement cancelled by `statement_timeout` (PostgreSQL `query_canceled`). */
    public const QUERY_CANCELED_SQLSTATE = '57014';

    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(sprintf(
            'Pencarian ini terlalu luas untuk diselesaikan. Persempit rentang waktunya, misalnya %d jam, atau tambah kata kunci yang lebih khas.',
            RuntimeLogPolicy::SUGGESTED_WINDOW_HOURS,
        ), previous: $previous);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => self::CODE,
            'suggested_window_hours' => RuntimeLogPolicy::SUGGESTED_WINDOW_HOURS,
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
