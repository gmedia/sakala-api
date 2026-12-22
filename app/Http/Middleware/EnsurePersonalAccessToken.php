<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Second gate of the token API (/api/token/v1), after `auth:sanctum`: the
 * request must have been authenticated by one of this app's personal access
 * tokens, never by anything else Sanctum might accept (a TransientToken from
 * a session). Sanctum's guard is bearer only (`sanctum.guard` is `[]`), so
 * this only fails if that changes; it fails closed with 401 TOKEN_INVALID.
 */
final class EnsurePersonalAccessToken
{
    /**
     * @throws AuthenticationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->currentAccessToken() instanceof PersonalAccessToken) {
            throw new AuthenticationException;
        }

        return $next($request);
    }
}
