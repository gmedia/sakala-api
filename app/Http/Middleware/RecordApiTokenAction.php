<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Deployment;
use App\Models\EnvironmentVariable;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\User;
use App\Support\ApiToken\ApiTokenAudit;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Writes `api_token.used` once for every successful (2xx) change made through
 * the token API (/api/token/v1): any method but GET and HEAD. Reads are not
 * recorded. The event names the token, the route, and what it changed (the
 * project, the deployment, or the variable key), never the IP address or user
 * agent (ApiTokenAudit).
 *
 * A token revoking itself (DELETE /token) is left out: that request writes
 * `api_token.revoked` with reason `self` instead. A failure to write the
 * event is reported and does not turn a change that already happened into an
 * error the client would retry.
 */
final class RecordApiTokenAction
{
    /** Routes that record their own audit event instead. */
    public const SELF_AUDITED_ROUTES = ['api.token.v1.token.destroy'];

    private const READ_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $this->records($request, $response)) {
            return $response;
        }

        /** @var User $user */
        $user = $request->user();
        /** @var PersonalAccessToken $token */
        $token = $user->currentAccessToken();

        try {
            ApiTokenAudit::recordUse($user, $token, (string) $request->route()?->getName(), $this->subject($request, $response));
        } catch (Throwable $exception) {
            report($exception);
        }

        return $response;
    }

    private function records(Request $request, Response $response): bool
    {
        $user = $request->user();

        return $response->isSuccessful()
            && ! in_array($request->getMethod(), self::READ_METHODS, true)
            && ! in_array($request->route()?->getName(), self::SELF_AUDITED_ROUTES, true)
            && $user instanceof User
            && $user->currentAccessToken() instanceof PersonalAccessToken;
    }

    /**
     * The project, the deployment (the one acted on, or the one created by a
     * deploy or rollback), and the variable key of the request.
     *
     * @return array{project_id: string|null, deployment_id: string|null, variable_key: string|null}
     */
    private function subject(Request $request, Response $response): array
    {
        $project = $request->route('project');
        $deployment = $request->route('deployment');
        $variable = $request->route('environmentVariable');
        $data = $response instanceof JsonResponse ? $response->getData(true) : null;
        $created = is_array($data) && is_array($data['data'] ?? null) ? $data['data'] : [];
        $routeName = (string) $request->route()?->getName();

        $deploymentId = match (true) {
            str_ends_with($routeName, '.deployments.store'), str_ends_with($routeName, '.deployments.rollback') => is_string($created['id'] ?? null) ? $created['id'] : null,
            $deployment instanceof Deployment => $deployment->id,
            default => null,
        };

        $variableKey = match (true) {
            $variable instanceof EnvironmentVariable => $variable->key,
            str_contains($routeName, '.environment-variables.') && is_string($created['key'] ?? null) => $created['key'],
            default => null,
        };

        return [
            'project_id' => $project instanceof Project ? $project->id : null,
            'deployment_id' => $deploymentId,
            'variable_key' => $variableKey,
        ];
    }
}
