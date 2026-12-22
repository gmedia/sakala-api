<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\SessionGeneration;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The SessionGeneration check for the browser routes and `broadcasting/auth`,
 * which do not run Sanctum's session check. A superseded session goes on as a
 * guest, and the route decides what a guest gets.
 */
final class EndSupersededSession
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');
        $user = $guard->user();

        if ($user instanceof User && ! SessionGeneration::isCurrent($request->session(), $user)) {
            $guard->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return $next($request);
    }
}
