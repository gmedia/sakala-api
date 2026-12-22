<?php

declare(strict_types=1);

use App\Enums\ApiTokenScope;
use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/*
 * The token API (/api/token/v1, api #130 PR C) as its contract states it
 * (docs/TOKEN_API.md): every route, the scope it needs, and what a request to
 * it looks like. Tests compare the router against this list, so a route added
 * to routes/token.php without a row here fails.
 */

/**
 * Method, path under /api/token/v1 with `{project}`, `{deployment}`, and
 * `{variable}` placeholders, the scope it needs (null: any token), and whether
 * it changes something (audited as `api_token.used`).
 *
 * @return array<string, array{method: string, path: string, scope: ApiTokenScope|null, write: bool}>
 */
function tokenApiEndpoints(): array
{
    return [
        'api.token.v1.token.show' => ['method' => 'GET', 'path' => 'token', 'scope' => null, 'write' => false],
        'api.token.v1.token.destroy' => ['method' => 'DELETE', 'path' => 'token', 'scope' => null, 'write' => true],
        'api.token.v1.projects.index' => ['method' => 'GET', 'path' => 'projects', 'scope' => ApiTokenScope::ProjectsRead, 'write' => false],
        'api.token.v1.projects.show' => ['method' => 'GET', 'path' => 'projects/{project}', 'scope' => ApiTokenScope::ProjectsRead, 'write' => false],
        'api.token.v1.projects.deployments.index' => ['method' => 'GET', 'path' => 'projects/{project}/deployments', 'scope' => ApiTokenScope::ProjectsRead, 'write' => false],
        'api.token.v1.projects.deployments.show' => ['method' => 'GET', 'path' => 'projects/{project}/deployments/{deployment}', 'scope' => ApiTokenScope::ProjectsRead, 'write' => false],
        'api.token.v1.projects.deployments.events' => ['method' => 'GET', 'path' => 'projects/{project}/deployments/{deployment}/events', 'scope' => ApiTokenScope::ProjectsRead, 'write' => false],
        'api.token.v1.projects.uptime.show' => ['method' => 'GET', 'path' => 'projects/{project}/uptime', 'scope' => ApiTokenScope::ProjectsRead, 'write' => false],
        'api.token.v1.projects.deployments.logs' => ['method' => 'GET', 'path' => 'projects/{project}/deployments/{deployment}/logs', 'scope' => ApiTokenScope::LogsRead, 'write' => false],
        'api.token.v1.projects.runtime-logs.index' => ['method' => 'GET', 'path' => 'projects/{project}/runtime-logs', 'scope' => ApiTokenScope::LogsRead, 'write' => false],
        'api.token.v1.projects.deployments.store' => ['method' => 'POST', 'path' => 'projects/{project}/deployments', 'scope' => ApiTokenScope::Deploy, 'write' => true],
        'api.token.v1.projects.deployments.rollback' => ['method' => 'POST', 'path' => 'projects/{project}/deployments/{deployment}/rollback', 'scope' => ApiTokenScope::Deploy, 'write' => true],
        'api.token.v1.projects.deployments.cancel' => ['method' => 'POST', 'path' => 'projects/{project}/deployments/{deployment}/cancel', 'scope' => ApiTokenScope::Deploy, 'write' => true],
        'api.token.v1.projects.environment-variables.index' => ['method' => 'GET', 'path' => 'projects/{project}/environment-variables', 'scope' => ApiTokenScope::VariablesRead, 'write' => false],
        'api.token.v1.projects.environment-variables.store' => ['method' => 'POST', 'path' => 'projects/{project}/environment-variables', 'scope' => ApiTokenScope::VariablesWrite, 'write' => true],
        'api.token.v1.projects.environment-variables.update' => ['method' => 'PATCH', 'path' => 'projects/{project}/environment-variables/{variable}', 'scope' => ApiTokenScope::VariablesWrite, 'write' => true],
        'api.token.v1.projects.environment-variables.destroy' => ['method' => 'DELETE', 'path' => 'projects/{project}/environment-variables/{variable}', 'scope' => ApiTokenScope::VariablesWrite, 'write' => true],
    ];
}

/** Turns on the token API and the flags of its optional routes, and fakes GitHub for deploys. */
function tokenApiSetUp(): void
{
    enableApiTokens();
    config()->set('sakala.uptime.enabled', true);
    config()->set('sakala.runtime_log_search.enabled', true);

    Http::fake([
        'api.github.com/repos/*/commits*' => Http::response([
            ['sha' => '3e91b22a2e560a9f42b9d0921ca9b66c94462e5d', 'commit' => ['message' => 'feat: from the CLI']],
        ], 200),
        '*' => Http::response([], 404),
    ]);
}

/**
 * A project of `$workspace` with one succeeded deployment and one variable,
 * enough for every token route to have something to act on.
 *
 * @return array{project: Project, deployment: Deployment, variable: EnvironmentVariable}
 */
function tokenApiProject(User $creator, Workspace $workspace): array
{
    $project = Project::factory()->inWorkspace($workspace, $creator)->create(['branch' => 'main']);
    $deployment = Deployment::factory()->for($project)->create(['status' => DeploymentStatus::Succeeded, 'branch' => 'main']);
    $variable = EnvironmentVariable::factory()->for($project)->create(['key' => 'APP_NAME', 'is_secret' => false]);

    return ['project' => $project, 'deployment' => $deployment, 'variable' => $variable];
}

/**
 * @param  array{project: Project, deployment: Deployment, variable: EnvironmentVariable}  $subject
 */
function tokenApiUri(string $path, array $subject): string
{
    return '/api/token/v1/'.strtr($path, [
        '{project}' => $subject['project']->id,
        '{deployment}' => $subject['deployment']->id,
        '{variable}' => (string) $subject['variable']->id,
    ]);
}

/** A body each write route accepts, so a refusal is never a validation error. */
function tokenApiBody(string $routeName): array
{
    return match ($routeName) {
        'api.token.v1.projects.deployments.store' => ['branch' => 'main'],
        'api.token.v1.projects.environment-variables.store' => ['key' => 'FROM_CLI', 'value' => 'yes', 'is_secret' => false],
        'api.token.v1.projects.environment-variables.update' => ['value' => 'changed'],
        default => [],
    };
}

/**
 * One request with a bearer token, as a new process would send it: no guard,
 * session, or header left from an earlier request.
 */
function tokenApiCall(object $test, string $plainText, string $method, string $uri, array $body = [], array $headers = []): TestResponse
{
    auth()->forgetGuards();
    $test->flushHeaders();

    return $test->withHeaders($headers)->withToken($plainText)->json($method, $uri, $body);
}
