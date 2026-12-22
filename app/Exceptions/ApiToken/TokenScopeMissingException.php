<?php

declare(strict_types=1);

namespace App\Exceptions\ApiToken;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A personal access token without the scope a token API route needs, such as
 * `deploy` on a read-only token. `required_scopes` lists what is missing; the
 * owner makes a new token with it in the Console. Mapped from Sanctum's
 * MissingAbilityException in bootstrap/app.php.
 */
final class TokenScopeMissingException extends RuntimeException implements ShouldntReport
{
    public const CODE = 'TOKEN_SCOPE_MISSING';

    /**
     * @param  list<string>  $requiredScopes
     */
    public function __construct(public readonly array $requiredScopes)
    {
        parent::__construct(sprintf(
            'Token ini tidak punya izin %s. Buat token baru dengan izin itu di Console.',
            implode(', ', $requiredScopes),
        ));
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => self::CODE,
            'required_scopes' => $this->requiredScopes,
        ], Response::HTTP_FORBIDDEN);
    }
}
