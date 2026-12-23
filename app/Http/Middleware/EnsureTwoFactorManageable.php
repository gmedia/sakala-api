<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\TwoFactorPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 404 while SAKALA_TWO_FACTOR_ENABLED is off, except to an account
 * that already enrolled: it still has to pass its challenge at login, so it
 * must be able to renew its recovery codes and to turn the factor off. Admins
 * pass too: resetting such an account asks them to confirm first.
 */
final class EnsureTwoFactorManageable
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless(
            TwoFactorPolicy::enabled() || ($user instanceof User && ($user->hasTwoFactorEnabled() || $user->isAdmin())),
            Response::HTTP_NOT_FOUND,
        );

        return $next($request);
    }
}
