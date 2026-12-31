<?php

declare(strict_types=1);

namespace App\Exceptions\Deployment;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Cancelling a push that does not wait any more: it started, a newer one took its place, or it was let go. */
final class WaitingPushGoneException extends RuntimeException implements ShouldntReport
{
    public const CODE = 'WAITING_PUSH_GONE';

    public function __construct()
    {
        parent::__construct('Push ini sudah tidak menunggu: deployment-nya sudah mulai, ada push yang lebih baru, atau push ini sudah tidak diperlukan. Muat ulang halaman untuk melihat keadaan terbaru.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => self::CODE,
        ], Response::HTTP_CONFLICT);
    }
}
