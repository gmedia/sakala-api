<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Runtime\RuntimeFeatures;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 404 for the whole token API (/api/token/v1) while
 * SAKALA_API_TOKENS_ENABLED is off, before any token is looked at, so a
 * client can tell "not on this server" from "token refused". Its own class,
 * unlike EnsureRuntimeFeatureEnabled, so the middleware priority list
 * (bootstrap/app.php) can run it before authentication without moving the
 * flag checks of Console routes.
 */
final class EnsureTokenApiEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(RuntimeFeatures::apiTokensEnabled(), Response::HTTP_NOT_FOUND);

        return $next($request);
    }
}
