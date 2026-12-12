<?php

declare(strict_types=1);

namespace App\Exceptions\Runtime;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A restart or an admin reconciliation of a project whose active deployment
 * the node serves as files (ServingMode::Files). No container runs, so the
 * node would fail the command with `runtime_workload_not_found`; nothing is
 * queued. A new deployment is what changes such a site.
 */
final class StaticFilesNoContainerException extends RuntimeException implements ShouldntReport
{
    public const CODE = 'STATIC_FILES_NO_CONTAINER';

    public function __construct()
    {
        parent::__construct('Situs statis ini disajikan langsung tanpa container, jadi tidak ada container yang bisa dinyalakan ulang. Deploy ulang kalau ingin memperbarui situsnya.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => self::CODE,
        ], Response::HTTP_CONFLICT);
    }
}
