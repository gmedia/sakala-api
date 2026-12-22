<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureLegalAcceptance;
use App\Http\Middleware\EnsurePersonalAccessToken;
use App\Http\Middleware\EnsureRuntimeFeatureEnabled;
use App\Http\Middleware\EnsureTokenApiEnabled;
use App\Http\Middleware\RecordApiTokenAction;
use App\Support\Runtime\RuntimeFeatures;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

/*
 * The token API's route table (api #130, PR C): exactly the allowlisted
 * routes of docs/TOKEN_API.md, each behind the flag, bearer authentication,
 * EnsurePersonalAccessToken, the per-token limiter, and the audit, in that
 * order, and each with its scope except /token.
 */

/** @return list<Route> */
function tokenRouteTableRoutes(): array
{
    return array_values(array_filter(
        app('router')->getRoutes()->getRoutes(),
        static fn (Route $route): bool => Str::startsWith($route->uri(), 'api/token'),
    ));
}

/** @return list<string> the route's middleware after the router resolved and sorted it */
function tokenRouteTableMiddleware(Route $route): array
{
    return array_values(array_filter(
        app('router')->gatherRouteMiddleware($route),
        static fn (mixed $middleware): bool => is_string($middleware),
    ));
}

test('the token API is exactly the allowlist, each route with its scope', function (): void {
    $actual = [];

    foreach (tokenRouteTableRoutes() as $route) {
        $abilities = array_values(array_filter(
            tokenRouteTableMiddleware($route),
            static fn (string $middleware): bool => str_starts_with($middleware, CheckAbilities::class),
        ));

        $actual[(string) $route->getName()] = [
            'method' => collect($route->methods())->first(static fn (string $method): bool => $method !== 'HEAD'),
            'path' => Str::after($route->uri(), 'api/token/v1/'),
            'abilities' => $abilities,
        ];
    }

    $expected = [];

    foreach (tokenApiEndpoints() as $name => $endpoint) {
        $expected[$name] = [
            'method' => $endpoint['method'],
            'path' => str_replace('{variable}', '{environmentVariable}', $endpoint['path']),
            'abilities' => $endpoint['scope'] === null ? [] : [CheckAbilities::class.':'.$endpoint['scope']->value],
        ];
    }

    ksort($actual);
    ksort($expected);

    expect($actual)->toBe($expected);
});

test('every token route checks the flag, the bearer token, that it is a personal access token, and the per-token limit, in that order', function (): void {
    $prefix = [
        EnsureTokenApiEnabled::class,
        Authenticate::class.':sanctum',
        EnsurePersonalAccessToken::class,
        ThrottleRequests::class.':token-api',
    ];

    foreach (tokenRouteTableRoutes() as $route) {
        $middleware = tokenRouteTableMiddleware($route);
        $positions = array_map(static fn (string $expected): int|false => array_search($expected, $middleware, true), $prefix);

        expect($positions)->not->toContain(false, (string) $route->getName());

        $sorted = $positions;
        sort($sorted);

        // The scope is checked before the route's models are loaded, and the audit wraps the response.
        $abilities = collect($middleware)->search(static fn (string $m): bool => str_starts_with($m, CheckAbilities::class));
        $bindings = array_search(SubstituteBindings::class, $middleware, true);

        expect($positions)->toBe($sorted, (string) $route->getName())
            ->and($middleware)->toContain(RecordApiTokenAction::class)
            ->and($abilities === false || ($abilities > $positions[3] && $abilities < $bindings))->toBeTrue((string) $route->getName())
            // No other guard: the session never stands in for a token.
            ->and(array_values(array_filter($middleware, static fn (string $m): bool => str_starts_with($m, Authenticate::class))))
            ->toBe([Authenticate::class.':sanctum'], (string) $route->getName());
    }
});

test('changes are limited per token on top of the general limit, deploys need the current terms, and runtime log search keeps its own limit', function (): void {
    foreach (tokenApiEndpoints() as $name => $endpoint) {
        $middleware = tokenRouteTableMiddleware(app('router')->getRoutes()->getByName($name));
        $writeLimited = in_array(ThrottleRequests::class.':token-api-write', $middleware, true);

        expect($writeLimited)->toBe($endpoint['write'] && $endpoint['scope'] !== null, $name);
    }

    foreach (['api.token.v1.projects.deployments.store', 'api.token.v1.projects.deployments.rollback'] as $name) {
        expect(tokenRouteTableMiddleware(app('router')->getRoutes()->getByName($name)))
            ->toContain(EnsureLegalAcceptance::class);
    }

    expect(tokenRouteTableMiddleware(app('router')->getRoutes()->getByName('api.token.v1.projects.runtime-logs.index')))
        ->toContain(ThrottleRequests::class.':log-search')
        ->toContain(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::RUNTIME_LOG_SEARCH);

    expect(tokenRouteTableMiddleware(app('router')->getRoutes()->getByName('api.token.v1.projects.uptime.show')))
        ->toContain(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::UPTIME);
});

test('no route outside the token API takes a bearer token', function (): void {
    $elsewhere = [];

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        if (Str::startsWith($route->uri(), 'api/token/')) {
            continue;
        }

        foreach (tokenRouteTableMiddleware($route) as $middleware) {
            if (str_starts_with($middleware, Authenticate::class) && $middleware !== Authenticate::class.':web') {
                $elsewhere[] = $route->uri().' => '.$middleware;
            }
        }
    }

    expect($elsewhere)->toBe([]);
});

test('nothing on the token API reveals a secret, manages tokens, or touches databases, buckets, Valkey, workspaces, or admin', function (): void {
    foreach (tokenRouteTableRoutes() as $route) {
        expect($route->uri())
            ->not->toContain('/value')
            ->not->toContain('api-tokens')
            ->not->toContain('databases')
            ->not->toContain('buckets')
            ->not->toContain('valkeys')
            ->not->toContain('workspaces')
            ->not->toContain('admin')
            ->not->toContain('agents');
    }
});
