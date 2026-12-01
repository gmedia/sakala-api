<?php

declare(strict_types=1);

namespace App\Exceptions\Workspace;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A workspace business rule the console reads by `code`; `message` is for
 * people and may change. Never reported: a refusal is an answer, not a fault.
 */
abstract class WorkspaceRuleException extends RuntimeException implements ShouldntReport
{
    abstract public function errorCode(): string;

    abstract public function status(): int;

    /** @return array<string, mixed> */
    public function context(): array
    {
        return [];
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->errorCode(),
            ...$this->context(),
        ], $this->status());
    }
}
