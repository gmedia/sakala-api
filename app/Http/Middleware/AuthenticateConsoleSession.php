<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\SessionGeneration;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sanctum's session check, which ends other sessions after a password change
 * or reset, run against the Console's `web` guard.
 *
 * Sanctum's own middleware takes its guards from `sanctum.guard`. That list is
 * empty so that `auth:sanctum` accepts a personal access token only, which
 * would also turn this check off. The body below is Sanctum 4.5's `handle()`
 * with that list replaced by {@see self::GUARDS}; the helpers are inherited.
 * It also ends a session whose SessionGeneration is no longer the account's.
 */
class AuthenticateConsoleSession extends AuthenticateSession
{
    /** The guards whose sessions carry a password hash to compare. */
    public const array GUARDS = ['web'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! $request->user()) {
            return $next($request);
        }

        $guards = Collection::make(self::GUARDS)
            ->mapWithKeys(fn (string $guard) => [$guard => $this->auth->guard($guard)])
            ->filter(fn ($guard) => $guard instanceof SessionGuard);

        $user = $request->user('web');

        if ($user instanceof User && ! SessionGeneration::isCurrent($request->session(), $user)) {
            $guards->each->logoutCurrentDevice();

            $request->session()->flush();

            throw new AuthenticationException('Unauthenticated.', ['web', 'sanctum']);
        }

        $shouldLogout = $guards->filter(
            fn ($guard, string $driver) => $request->session()->has('password_hash_'.$driver)
        )->filter(
            fn ($guard, string $driver) => ! $this->validatePasswordHash(
                $guard,
                $request->user($driver)?->getAuthPassword(),
                $request->session()->get('password_hash_'.$driver)
            )
        );

        if ($shouldLogout->isNotEmpty()) {
            $shouldLogout->each->logoutCurrentDevice();

            $request->session()->flush();

            throw new AuthenticationException('Unauthenticated.', [...$shouldLogout->keys()->all(), 'sanctum']);
        }

        return tap($next($request), function () use ($request, $guards): void {
            if (! is_null($guard = $this->getFirstGuardWithUser($guards->keys()))) {
                $this->storePasswordHashInSession($request, $guard);
            }
        });
    }
}
