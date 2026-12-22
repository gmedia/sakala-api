<?php

declare(strict_types=1);

use App\Enums\ApiTokenScope;
use App\Http\Controllers\Api\Token\TokenController;
use App\Http\Controllers\Api\Token\TokenProjectController;
use App\Http\Controllers\Api\V1\Deployment\DeploymentController;
use App\Http\Controllers\Api\V1\Project\EnvironmentVariableController;
use App\Http\Controllers\Api\V1\Project\ProjectController;
use App\Http\Controllers\Api\V1\Project\ProjectRuntimeLogController;
use App\Http\Controllers\Api\V1\Uptime\ProjectUptimeController;
use App\Http\Middleware\EnsureLegalAcceptance;
use App\Http\Middleware\EnsurePersonalAccessToken;
use App\Http\Middleware\EnsureRuntimeFeatureEnabled;
use App\Http\Middleware\EnsureTokenApiEnabled;
use App\Http\Middleware\RecordApiTokenAction;
use App\Support\Runtime\RuntimeFeatures;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Token API v1 Routes (api #130)
|--------------------------------------------------------------------------
|
| /api/token/v1: what the Sakala CLI, CI, and AI agents reach with a personal
| access token. An allowlist: nothing else in the API takes a token. 404 while
| SAKALA_API_TOKENS_ENABLED is off. Outside the v1 group's `throttle:api`.
| Contract: docs/TOKEN_API.md and the snapshot docs/openapi/token-v1.json.
|
| Order: the flag, then bearer authentication (`auth:sanctum`, bearer only),
| then EnsurePersonalAccessToken, then the per-token limiter, then the audit
| of changes. Every route but /token needs a scope (`abilities:`). Policies
| bind a token to its workspace and never give it admin powers.
|
| Never here: revealing secret values, creating, changing, or deleting
| projects, workspaces and members, databases, buckets, Valkey, the account,
| notifications, admin, agent provisioning, and token management.
*/

$scope = static fn (ApiTokenScope $scope): string => 'abilities:'.$scope->value;

Route::prefix('token/v1')
    ->name('api.token.v1.')
    ->middleware([
        EnsureTokenApiEnabled::class,
        'auth:sanctum',
        EnsurePersonalAccessToken::class,
        'throttle:token-api',
        RecordApiTokenAction::class,
    ])
    ->whereUuid(['project', 'deployment'])
    // At most 18 digits, so the ID always fits a bigint.
    ->where(['environmentVariable' => '[0-9]{1,18}'])
    ->scopeBindings()
    ->group(function () use ($scope): void {
        Route::get('token', [TokenController::class, 'show'])->name('token.show');
        Route::delete('token', [TokenController::class, 'destroy'])->name('token.destroy');

        Route::middleware($scope(ApiTokenScope::ProjectsRead))->group(function (): void {
            Route::get('projects', [TokenProjectController::class, 'index'])->name('projects.index');
            Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
            Route::get('projects/{project}/deployments', [DeploymentController::class, 'index'])->name('projects.deployments.index');
            Route::get('projects/{project}/deployments/{deployment}', [DeploymentController::class, 'show'])->name('projects.deployments.show');
            Route::get('projects/{project}/deployments/{deployment}/events', [DeploymentController::class, 'events'])->name('projects.deployments.events');
            Route::get('projects/{project}/uptime', ProjectUptimeController::class)
                ->middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::UPTIME)
                ->name('projects.uptime.show');
        });

        Route::middleware($scope(ApiTokenScope::LogsRead))->group(function (): void {
            Route::get('projects/{project}/deployments/{deployment}/logs', [DeploymentController::class, 'logs'])->name('projects.deployments.logs');
            Route::get('projects/{project}/runtime-logs', ProjectRuntimeLogController::class)
                ->middleware([EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::RUNTIME_LOG_SEARCH, 'throttle:log-search'])
                ->name('projects.runtime-logs.index');
        });

        Route::middleware([$scope(ApiTokenScope::Deploy), 'throttle:token-api-write'])->group(function (): void {
            Route::post('projects/{project}/deployments', [DeploymentController::class, 'store'])
                ->middleware(EnsureLegalAcceptance::class)
                ->name('projects.deployments.store');
            Route::post('projects/{project}/deployments/{deployment}/rollback', [DeploymentController::class, 'rollback'])
                ->middleware(EnsureLegalAcceptance::class)
                ->name('projects.deployments.rollback');
            Route::post('projects/{project}/deployments/{deployment}/cancel', [DeploymentController::class, 'cancel'])
                ->name('projects.deployments.cancel');
        });

        Route::get('projects/{project}/environment-variables', [EnvironmentVariableController::class, 'index'])
            ->middleware($scope(ApiTokenScope::VariablesRead))
            ->name('projects.environment-variables.index');

        Route::middleware([$scope(ApiTokenScope::VariablesWrite), 'throttle:token-api-write'])->group(function (): void {
            Route::post('projects/{project}/environment-variables', [EnvironmentVariableController::class, 'store'])
                ->name('projects.environment-variables.store');
            Route::patch('projects/{project}/environment-variables/{environmentVariable}', [EnvironmentVariableController::class, 'update'])
                ->name('projects.environment-variables.update');
            Route::delete('projects/{project}/environment-variables/{environmentVariable}', [EnvironmentVariableController::class, 'destroy'])
                ->name('projects.environment-variables.destroy');
        });
    });
