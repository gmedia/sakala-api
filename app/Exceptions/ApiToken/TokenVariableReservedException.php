<?php

declare(strict_types=1);

namespace App\Exceptions\ApiToken;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A personal access token tried to write a variable name that decides what
 * runs (TokenReservedVariable). A validation answer with a `code` on top: the
 * message is also in `errors.key`, so a client that only knows validation
 * errors shows it. A Console session never gets it, so only the token API's
 * document describes it (TokenApiDocumentation).
 */
final class TokenVariableReservedException extends RuntimeException implements ShouldntReport
{
    public const CODE = 'TOKEN_VARIABLE_RESERVED';

    public const STATUS = Response::HTTP_UNPROCESSABLE_ENTITY;

    public function __construct(public readonly string $key)
    {
        parent::__construct(sprintf('Variabel %s menentukan apa yang dijalankan aplikasi, jadi tidak bisa diubah lewat token. Ubah di Console.', $key));
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => self::CODE,
            'key' => $this->key,
            'errors' => ['key' => [$this->getMessage()]],
        ], self::STATUS);
    }
}
