<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Auth\PendingTwoFactorLogin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets logout abandon a login that waits for its second factor. Nobody is
 * signed in then, so `auth:web`, which this runs before (bootstrap/app.php),
 * would answer 401 and leave the pending login in place.
 */
final class LogOutPendingTwoFactorLogin
{
    public function __construct(
        private readonly PendingTwoFactorLogin $pendingLogin,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || $this->pendingLogin->find($request->session()) === null) {
            return $next($request);
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
