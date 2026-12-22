<?php

declare(strict_types=1);

namespace App\Support\Scramble;

use App\Enums\ApiTokenScope;
use App\Exceptions\ApiToken\TokenInvalidException;
use App\Exceptions\ApiToken\TokenScopeMissingException;
use App\Exceptions\ApiToken\TokenVariableReservedException;
use App\Exceptions\Auth\LegalAcceptanceRequiredException;
use App\Http\Middleware\EnsureLegalAcceptance;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\Header;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityRequirement;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Server;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Routing\Router;
use Illuminate\Validation\ValidationException;

/**
 * The token API (/api/token/v1, api #130) as a separate OpenAPI document,
 * `token`, next to the Console's `default` one. Its committed snapshot,
 * docs/openapi/token-v1.json (`composer docs:export:token`), is the contract
 * the Sakala CLI is written against; CI compares it with the base branch's
 * with oasdiff and fails on a breaking change. Everything that could differ
 * between machines (server URL, version from the environment) is fixed here
 * so the snapshot only changes when the contract does.
 */
final class TokenApiDocumentation
{
    /** Scramble API name: `scramble:export --api=token`. */
    public const API = 'token';

    /** Path prefix of the token API routes (routes/token.php). */
    public const API_PATH = 'api/token/v1';

    /** Version in the document's `info`; a new major path (`token/v2`) gets a document of its own. */
    public const VERSION = 'v1';

    /** Name of the bearer security scheme. */
    public const SECURITY_SCHEME = 'personalAccessToken';

    /** Where the committed snapshot lives, relative to the repository root. */
    public const SNAPSHOT_PATH = 'docs/openapi/token-v1.json';

    /**
     * Registers the document. Call after every transformer meant for the
     * default document too: the token API starts as a copy of it.
     */
    public static function register(): void
    {
        Scramble::registerApi(self::API, [
            'api_path' => self::API_PATH,
            'info' => [
                'version' => self::VERSION,
                'description' => 'Token API of Sakala: what the Sakala CLI, CI, and AI agents reach with a personal access token. Contract: docs/TOKEN_API.md.',
            ],
            'ui' => [
                'title' => 'Sakala Token API',
            ],
        ])
            ->expose(
                ui: static fn (Router $router, mixed $action) => $router->get('docs/token-api', $action)->name('scramble.token.docs.ui'),
                document: static fn (Router $router, mixed $action) => $router->get('docs/token-api.json', $action)->name('scramble.token.docs.document'),
            )
            ->withOperationTransformers(static function (Operation $operation, RouteInfo $routeInfo): void {
                self::describeOperation($operation, self::scopesOf($routeInfo), self::needsLegalAcceptance($routeInfo));
            })
            ->withDocumentTransformers(static function (OpenApi $openApi): void {
                // Relative, so the snapshot does not depend on APP_URL.
                $openApi->servers = [Server::make('/'.self::API_PATH)];
                $openApi->secure(
                    SecurityScheme::http('bearer')
                        ->as(self::SECURITY_SCHEME)
                        ->setDescription('A personal access token (`skl_pat_…`) made in the Console, sent as `Authorization: Bearer <token>`.'),
                );
                // The token API's own answers to a missing token and a missing scope.
                $openApi->components->responses['AuthenticationException'] = self::tokenInvalidResponse();
                $openApi->components->responses['AuthorizationException'] = self::forbiddenResponse(needsLegalAcceptance: false);
            });
    }

    /**
     * The scopes a route needs, from its `abilities:` middleware.
     *
     * @return list<string>
     */
    public static function scopesOf(RouteInfo $routeInfo): array
    {
        $scopes = [];

        foreach ($routeInfo->route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'abilities:')) {
                array_push($scopes, ...explode(',', substr($middleware, strlen('abilities:'))));
            }
        }

        return $scopes;
    }

    /** Whether a route refuses an owner who has not accepted the current terms (deploy and rollback). */
    public static function needsLegalAcceptance(RouteInfo $routeInfo): bool
    {
        return in_array(EnsureLegalAcceptance::class, $routeInfo->route->gatherMiddleware(), true);
    }

    /**
     * Each operation names the scopes it needs in its security requirement,
     * its 403 lists only the codes that route can answer, and its 429 carries
     * the rate limit headers.
     *
     * @param  list<string>  $scopes
     */
    private static function describeOperation(Operation $operation, array $scopes, bool $needsLegalAcceptance): void
    {
        $operation->security = [new SecurityRequirement([self::SECURITY_SCHEME => $scopes])];

        if (in_array(ApiTokenScope::VariablesWrite->value, $scopes, true)) {
            self::describeReservedVariable($operation);
        }

        if ($scopes !== []) {
            $operation->description = trim(sprintf('Needs the `%s` scope. %s', implode('`, `', $scopes), $operation->description));
        }

        if (isset($operation->responses)) {
            foreach ($operation->responses as $key => $response) {
                if ($response instanceof Response && (int) $response->code === 429) {
                    $operation->responses[$key] = self::tooManyRequestsResponse();
                }

                $forbidden = ($response instanceof Response && (int) $response->code === 403)
                    || ($response instanceof Reference && $response->referenceType === 'responses' && ltrim((string) $response->fullName, '\\') === AuthorizationException::class);

                if ($forbidden && $needsLegalAcceptance) {
                    $operation->responses[$key] = self::forbiddenResponse(needsLegalAcceptance: true);
                }
            }
        }
    }

    /**
     * The 422 of writing a variable: a validation error, or
     * TOKEN_VARIABLE_RESERVED, which has the same shape plus `code` and `key`.
     * Deleting validates nothing, so it only answers the latter.
     */
    private static function describeReservedVariable(Operation $operation): void
    {
        $validates = strtolower((string) $operation->method) !== 'delete';
        $body = (new ObjectType)
            ->addProperty('message', (new StringType)->setDescription('Errors overview.'))
            ->addProperty('errors', (new ObjectType)
                ->setDescription('A detailed description of each field that failed validation; `key` with `TOKEN_VARIABLE_RESERVED`.')
                ->additionalProperties((new ArrayType)->setItems(new StringType)))
            ->addProperty('code', (new StringType)->enum([TokenVariableReservedException::CODE])->setDescription($validates ? 'Absent for a validation error.' : ''))
            ->addProperty('key', (new StringType)->setDescription('Only with `TOKEN_VARIABLE_RESERVED`: the refused name.'))
            ->setRequired($validates ? ['message', 'errors'] : ['message', 'errors', 'code', 'key']);

        $reserved = 'the name decides what the build or the container runs or loads (`RAILPACK_*`, `LD_PRELOAD`, `NODE_OPTIONS`, and similar), so a token may not create, change, or delete it (`TOKEN_VARIABLE_RESERVED`); change it in the Console.';
        $response = Response::make(TokenVariableReservedException::STATUS)
            ->setDescription($validates ? 'Validation error (no `code`), or '.$reserved : ucfirst($reserved))
            ->setContent('application/json', Schema::fromType($body));

        $operation->responses = [
            ...array_filter($operation->responses ?? [], static fn (mixed $existing): bool => ! self::isValidationResponse($existing)),
            $response,
        ];
    }

    private static function isValidationResponse(mixed $response): bool
    {
        return ($response instanceof Response && (int) $response->code === TokenVariableReservedException::STATUS)
            || ($response instanceof Reference && $response->referenceType === 'responses' && ltrim((string) $response->fullName, '\\') === ValidationException::class);
    }

    private static function tokenInvalidResponse(): Response
    {
        $body = (new ObjectType)
            ->addProperty('message', (new StringType)->setDescription('Error overview, in Indonesian.'))
            ->addProperty('code', (new StringType)->enum([TokenInvalidException::CODE]))
            ->setRequired(['message', 'code']);

        return Response::make(401)
            ->setDescription('No usable token: none sent, unknown, expired, revoked, or its owner left the token\'s workspace. Make a new token in the Console.')
            ->setContent('application/json', Schema::fromType($body));
    }

    private static function forbiddenResponse(bool $needsLegalAcceptance): Response
    {
        $codes = $needsLegalAcceptance
            ? [TokenScopeMissingException::CODE, LegalAcceptanceRequiredException::CODE]
            : [TokenScopeMissingException::CODE];

        $body = (new ObjectType)
            ->addProperty('message', (new StringType)->setDescription('Error overview; Indonesian when `code` is present.'))
            ->addProperty('code', (new StringType)->enum($codes)->setDescription('Absent for a denial by role or workspace, which carries no code.'))
            ->addProperty('required_scopes', (new ArrayType)->setItems((new StringType)->enum(ApiTokenScope::values()))->setDescription('Only with `TOKEN_SCOPE_MISSING`: the scopes the token lacks.'))
            ->setRequired(['message']);

        $description = $needsLegalAcceptance
            ? 'The token lacks the scope (`TOKEN_SCOPE_MISSING`), the owner must accept the current terms in the Console first (`LEGAL_ACCEPTANCE_REQUIRED`), or the owner\'s role in the workspace does not allow it, or the project is outside the token\'s workspace (no `code`).'
            : 'The token lacks the scope (`TOKEN_SCOPE_MISSING`), or the owner\'s role in the workspace does not allow it, or the project is outside the token\'s workspace (no `code`).';

        return Response::make(403)
            ->setDescription($description)
            ->setContent('application/json', Schema::fromType($body));
    }

    private static function tooManyRequestsResponse(): Response
    {
        $body = (new ObjectType)
            ->addProperty('message', (new StringType)->setDescription('Error overview.'))
            ->setRequired(['message']);

        return Response::make(429)
            ->setDescription('Rate limited: per token, per minute (`token-api`, and `token-api-write` for changes; runtime log search also per account). Wait `Retry-After` seconds.')
            ->setContent('application/json', Schema::fromType($body))
            ->addHeader('Retry-After', new Header(description: 'Seconds until the limit that was hit allows a request again.', required: true, schema: Schema::fromType(new IntegerType)))
            ->addHeader('X-RateLimit-Limit', new Header(description: 'Requests per minute of the limit that was hit.', required: true, schema: Schema::fromType(new IntegerType)))
            ->addHeader('X-RateLimit-Remaining', new Header(description: 'Always 0 here.', required: true, schema: Schema::fromType(new IntegerType)))
            ->addHeader('X-RateLimit-Reset', new Header(description: 'Unix time, in seconds, when the limit allows a request again.', required: true, schema: Schema::fromType(new IntegerType)));
    }
}
