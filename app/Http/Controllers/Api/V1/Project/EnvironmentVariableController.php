<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Project;

use App\Actions\Project\CreateEnvironmentVariableAction;
use App\Actions\Project\DeleteEnvironmentVariableAction;
use App\Actions\Project\RevealEnvironmentVariableValueAction;
use App\Actions\Project\UpdateEnvironmentVariableAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Project\EnvironmentVariableRequest;
use App\Http\Requests\Api\V1\Project\UpdateEnvironmentVariableRequest;
use App\Http\Resources\Api\V1\Project\EnvironmentVariableResource;
use App\Http\Resources\Api\V1\Project\EnvironmentVariableValueResource;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Models\User;
use App\Support\Project\TokenVariableWrites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class EnvironmentVariableController extends Controller
{
    /**
     * List the project's variables.
     *
     * Newest first, all at once. `value` is present only for variables that are not secret.
     */
    public function index(Project $project): AnonymousResourceCollection
    {
        $this->authorize('view', $project);

        return EnvironmentVariableResource::collection(
            $project->environmentVariables()
                ->latest()
                ->get()
        );
    }

    /**
     * Add a variable to the project.
     *
     * Secret unless `is_secret` is false. 422 on `key` when the project already has it. A personal access token gets
     * 422 `TOKEN_VARIABLE_RESERVED` for a name that decides what the build or the container runs.
     */
    public function store(
        Project $project,
        EnvironmentVariableRequest $request,
        CreateEnvironmentVariableAction $action
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $environmentVariable = $action->handle($user, $request->toData());

        return (new EnvironmentVariableResource($environmentVariable))
            ->withRedeployRequired(self::redeployRequired($user, $project->refresh()))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Update a value or its secret flag. The running deployment keeps the old
     * value until the next deployment: see `redeploy_required`. A personal access token that sets `is_secret` to
     * false on a secret must send a new `value` with it, else 422 on `is_secret`, and gets 422
     * `TOKEN_VARIABLE_RESERVED` for a name that decides what the build or the container runs.
     *
     * @scramble-return EnvironmentVariableResource
     */
    public function update(
        Project $project,
        EnvironmentVariable $environmentVariable,
        UpdateEnvironmentVariableRequest $request,
        UpdateEnvironmentVariableAction $action,
    ): EnvironmentVariableResource {
        /** @var User $user */
        $user = $request->user();
        $updated = $action->handle($user, $environmentVariable, $request->newValue(), $request->newIsSecret());

        return (new EnvironmentVariableResource($updated))
            ->withRedeployRequired(self::redeployRequired($user, $project->refresh()));
    }

    /**
     * Delete a variable of the project.
     *
     * A personal access token gets 422 `TOKEN_VARIABLE_RESERVED` for a name that decides what the build or the
     * container runs.
     */
    public function destroy(
        Project $project,
        DeleteEnvironmentVariableAction $action,
        EnvironmentVariable $environmentVariable
    ): Response {
        $this->authorize('update', $project);

        /** @var User $user */
        $user = request()->user();
        $action->handle($user, $environmentVariable);

        return response()->noContent();
    }

    public function value(
        Project $project,
        EnvironmentVariable $environmentVariable,
        RevealEnvironmentVariableValueAction $action,
    ): JsonResponse {
        $this->authorize('update', $project);

        /** @var User $user */
        $user = request()->user();

        return (new EnvironmentVariableValueResource($action->handle($project, $environmentVariable, $user)))
            ->response();
    }

    /** A token never learns whether a value it wrote equals the deployed one. */
    private static function redeployRequired(User $user, Project $project): bool
    {
        return $user->actsThroughAccessToken() ? TokenVariableWrites::requiresRedeploy($project) : $project->requiresRedeploy();
    }
}
