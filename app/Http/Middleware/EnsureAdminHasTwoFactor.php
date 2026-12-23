<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\TwoFactor\TwoFactorRequiredForAdminException;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells an admin who still has to enrol why the admin routes are closed.
 * User::isAdmin() is what closes them, here and in every policy; without this
 * the answer would be the plain 403 of someone who is not an admin.
 */
final class EnsureAdminHasTwoFactor
{
    /** @throws TwoFactorRequiredForAdminException */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->hasAdminRoleWithoutRequiredTwoFactor()) {
            throw new TwoFactorRequiredForAdminException;
        }

        return $next($request);
    }
}
