<?php

declare(strict_types=1);

namespace App\Exceptions\ApiToken;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request to the token API (/api/token/v1) without a usable personal access
 * token: none sent, unknown, expired, revoked, a legacy one without a
 * workspace, or its owner no longer a member of the token's workspace. The
 * answer does not say which, so a guessed token learns nothing. Mapped from
 * AuthenticationException for `api/token/*` in bootstrap/app.php.
 */
final class TokenInvalidException extends RuntimeException implements ShouldntReport
{
    public const CODE = 'TOKEN_INVALID';

    public function __construct()
    {
        parent::__construct('Token tidak valid atau sudah berakhir. Buat token baru di Console.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => self::CODE,
        ], Response::HTTP_UNAUTHORIZED);
    }
}
