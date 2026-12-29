<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A rule of a managed resource (a database, ADR-020, a bucket, ADR-021, or
 * a Valkey store, ADR-023) or of a custom domain (ADR-024)
 * the console reads by `code`; `message` is for people and may change. Every
 * concrete subclass declares CODE, STATUS, CONTEXT (field => OpenAPI type of
 * the extra fields), and DESCRIPTION, which
 * ManagedResourceRuleExceptionToResponseExtension documents.
 *
 * A refusal is an answer, not a fault, so it is never reported
 * (ShouldntReport): no ERROR line and no stack trace in the log, which for
 * campus verification would also carry part of the address. Every status
 * a subclass declares, including the 503 of a feature not set up, is a
 * documented state the response already explains.
 */
abstract class ManagedResourceRuleException extends RuntimeException implements ShouldntReport
{
    public const CODE = '';

    public const STATUS = 409;

    /** @var array<string, string> Extra field => `integer`, `boolean`, `string`, `nullable-string`, `array`, `string-list` (array of strings), `workspace-list` (array of `id`, `name`, `slug`), or `project-move-shortfalls`. */
    public const CONTEXT = [];

    /** What the response says about the code, for the OpenAPI document. */
    public const DESCRIPTION = '';

    /** @return array<string, mixed> */
    public function context(): array
    {
        return [];
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => static::CODE,
            ...$this->context(),
        ], static::STATUS);
    }
}
