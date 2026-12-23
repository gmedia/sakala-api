<?php

declare(strict_types=1);

use App\Exceptions\ApiToken\TokenInvalidException;
use App\Exceptions\ApiToken\TokenScopeMissingException;
use App\Exceptions\GitHub\GithubRateLimitedException;
use App\Http\Middleware\EndSupersededSession;
use App\Http\Middleware\EnsureAdminHasTwoFactor;
use App\Http\Middleware\EnsureFirstPartyOrigin;
use App\Http\Middleware\EnsurePersonalAccessToken;
use App\Http\Middleware\EnsureTokenApiEnabled;
use App\Http\Middleware\LogOutPendingTwoFactorLogin;
use App\Http\Middleware\PreventRequestForgery;
use App\Services\Auth\ConsoleAuthenticationRedirect;
use App\Support\Http\MissingModel;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as FrameworkPreventRequestForgery;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => ['web', EnsureFirstPartyOrigin::class, 'auth:web']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();

        // Scopes of personal access tokens on /api/token/v1 (routes/token.php):
        // `abilities:<scope>` needs every listed ApiTokenScope value.
        $middleware->alias([
            'abilities' => CheckAbilities::class,
        ]);

        // The router sorts middleware by priority, which would otherwise put
        // authentication, the limiters, and route model binding ahead of the
        // token API's own checks. Keep them in the order of routes/token.php:
        // the flag (404 before any token is read), authentication, the
        // personal access token check, the limiters, the scope, and only then
        // the models of the route.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: EnsureTokenApiEnabled::class);
        $middleware->appendToPriorityList(after: AuthenticatesRequests::class, append: EnsurePersonalAccessToken::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: CheckAbilities::class);

        // Before the models of the route, so every admin route gives an admin
        // who still has to enrol the same answer.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureAdminHasTwoFactor::class);

        // Before authentication, which would refuse a login that still waits
        // for its second factor.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: LogOutPendingTwoFactorLogin::class);
        // Likewise, so a superseded session is a guest by the time `auth:web` looks.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: EndSupersededSession::class);
        $middleware->web(append: [EndSupersededSession::class]);

        // Same checks as the framework's, with XSRF-TOKEN on its own domain.
        $middleware->web(replace: [
            FrameworkPreventRequestForgery::class => PreventRequestForgery::class,
        ]);

        // Browser routes (GitHub App install) have no login page of their own.
        $middleware->redirectGuestsTo(
            static fn (): string => app(ConsoleAuthenticationRedirect::class)->login(),
        );

        // The API is only reachable through the edge proxy chain
        // (Cloudflare -> host Caddy -> nginx -> PHP-FPM), so without trusting
        // it every request appears to come from the last internal hop. That
        // breaks the per-IP rate limiters on login, registration, OAuth, and
        // email verification, which would then throttle all users together,
        // and it makes audit logs useless.
        //
        // Only private ranges and loopback are trusted: those are the hops we
        // operate. A forwarded header arriving from anywhere else is ignored,
        // so a client cannot spoof its own address.
        $middleware->trustProxies(at: [
            '127.0.0.1',
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'broadcasting/auth'),
        );

        // A missing record answers 404 without naming the model class or
        // echoing the ID, which Laravel's message does even in production.
        $exceptions->map(ModelNotFoundException::class, MissingModel::toHttpException(...));

        // The token API answers a missing or unusable token with a stable code
        // the CLI acts on (401 TOKEN_INVALID), and a missing scope with the
        // scopes it needs (403 TOKEN_SCOPE_MISSING). The Console's 401 stays
        // as it was.
        $exceptions->map(
            AuthenticationException::class,
            static fn (AuthenticationException $exception): Throwable => request()->is('api/token/*') ? new TokenInvalidException : $exception,
        );
        $exceptions->map(
            MissingAbilityException::class,
            static fn (MissingAbilityException $exception): Throwable => new TokenScopeMissingException(
                array_values(array_map(strval(...), $exception->abilities())),
            ),
        );

        // Calls that use ->throw() still answer honestly when GitHub limits us.
        $exceptions->map(
            RequestException::class,
            static fn (RequestException $exception): Throwable => GithubRateLimitedException::fromResponse($exception->response) ?? $exception,
        );
    })->create();
