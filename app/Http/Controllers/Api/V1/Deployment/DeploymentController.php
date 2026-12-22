<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Deployment;

use App\Actions\Deployment\CancelDeploymentAction;
use App\Actions\Deployment\CreateDeploymentAction;
use App\Actions\Deployment\GetDeploymentCollectionAction;
use App\Actions\Deployment\GetDeploymentEventAction;
use App\Actions\Deployment\GetDeploymentLogAction;
use App\Actions\Deployment\RollbackDeploymentAction;
use App\Enums\DeploymentStatus;
use App\Exceptions\Bucket\BucketEndpointUnavailableException;
use App\Exceptions\Bucket\BucketKeyRotatingException;
use App\Exceptions\Bucket\BucketNotReadyException;
use App\Exceptions\Classroom\ClassroomBuildLimitException;
use App\Exceptions\Classroom\ClassroomContainerLimitException;
use App\Exceptions\Database\DatabaseEndpointUnavailableException;
use App\Exceptions\Database\DatabaseNotReadyException;
use App\Exceptions\GitHub\GithubRateLimitedException;
use App\Exceptions\GitHub\GithubUnavailableException;
use App\Exceptions\Runtime\BuildRateLimitExceededException;
use App\Exceptions\Runtime\DeploymentNotRollbackTargetException;
use App\Exceptions\Valkey\ValkeyNodeMismatchException;
use App\Exceptions\Valkey\ValkeyNotReadyException;
use App\Exceptions\Valkey\ValkeyPasswordRotatingException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Deployment\IndexDeploymentLogRequest;
use App\Http\Requests\Api\V1\Deployment\IndexDeploymentRequest;
use App\Http\Requests\Api\V1\Deployment\PaginateDeploymentRequest;
use App\Http\Requests\Api\V1\Deployment\RollbackDeploymentRequest;
use App\Http\Requests\Api\V1\Deployment\StoreDeploymentRequest;
use App\Http\Resources\Api\V1\Deployment\DeploymentEventResource;
use App\Http\Resources\Api\V1\Deployment\DeploymentLogResource;
use App\Http\Resources\Api\V1\Deployment\DeploymentResource;
use App\Models\Deployment;
use App\Models\Project;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class DeploymentController extends Controller
{
    /**
     * Deploy the project.
     *
     * Deploys the branch head, or with `commit_sha` that commit once GitHub confirms it is in the branch's history
     * (422 on `commit_sha` when it is unknown or not on the branch). The live or kept previous image of that commit
     * is reused when nothing that affects the build changed, unless `force_build` is true.
     *
     * @throws GithubUnavailableException
     * @throws GithubRateLimitedException
     * @throws BuildRateLimitExceededException
     * @throws ClassroomContainerLimitException
     * @throws ClassroomBuildLimitException
     * @throws DatabaseEndpointUnavailableException
     * @throws DatabaseNotReadyException
     * @throws BucketEndpointUnavailableException
     * @throws BucketNotReadyException
     * @throws BucketKeyRotatingException
     * @throws ValkeyNotReadyException
     * @throws ValkeyPasswordRotatingException
     * @throws ValkeyNodeMismatchException
     */

    // Untuk Testing
    #[HeaderParameter(
        'Idempotency-Key',
        description: 'Unique key used to safely retry a deployment request.',
        type: 'string',
        example: '550e8400-e29b-41d4-a716-446655440000',
    )]
    public function store(
        StoreDeploymentRequest $request,
        Project $project,
        CreateDeploymentAction $action
    ): JsonResponse {
        $deployment = $action->handle(
            project: $project,
            user: $request->user(),
            data: $request->toData()
        );

        return (new DeploymentResource($deployment))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Roll back to a deployment.
     *
     * Creates a deployment (`trigger: rollback`) with this deployment's commit and recorded settings, the project's
     * current variables, and its image when the node still has it (otherwise it builds that commit). Pauses auto-deploy
     * when it was on. Answers 201 with the new deployment; with the same `Idempotency-Key` again, the same one. 409
     * `DEPLOYMENT_NOT_ROLLBACK_TARGET` with `reason` when this deployment cannot be gone back to, and every error of
     * creating a deployment otherwise.
     *
     * @throws DeploymentNotRollbackTargetException
     * @throws GithubUnavailableException
     * @throws GithubRateLimitedException
     * @throws BuildRateLimitExceededException
     * @throws ClassroomContainerLimitException
     * @throws ClassroomBuildLimitException
     * @throws DatabaseEndpointUnavailableException
     * @throws DatabaseNotReadyException
     * @throws BucketEndpointUnavailableException
     * @throws BucketNotReadyException
     * @throws BucketKeyRotatingException
     * @throws ValkeyNotReadyException
     * @throws ValkeyPasswordRotatingException
     * @throws ValkeyNodeMismatchException
     */
    #[HeaderParameter(
        'Idempotency-Key',
        description: 'Unique key used to safely retry a rollback request.',
        type: 'string',
        example: '550e8400-e29b-41d4-a716-446655440000',
    )]
    public function rollback(
        RollbackDeploymentRequest $request,
        Project $project,
        Deployment $deployment,
        RollbackDeploymentAction $action,
    ): JsonResponse {
        $rollback = $action->handle(
            project: $project,
            target: $deployment,
            user: $request->user(),
            idempotencyKey: $request->getIdempotencyKey(),
        );

        return (new DeploymentResource($rollback))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Show one deployment of the project.
     *
     * @scramble-return DeploymentResource
     */
    public function show(
        Project $project,
        Deployment $deployment
    ): DeploymentResource {
        Gate::authorize('view', $project);

        return new DeploymentResource($deployment);
    }

    /**
     * List the project's deployments.
     *
     * Newest first, by page. `filter` keeps those created in the last 7 or 30 days, and `search` is a deployment
     * number (`sequence`).
     */
    public function index(
        IndexDeploymentRequest $request,
        Project $project,
        GetDeploymentCollectionAction $action,
    ): AnonymousResourceCollection {
        $deployments = $action->handle(
            project: $project,
            data: $request->toData(),
        );

        return DeploymentResource::collection($deployments);
    }

    /**
     * Cancel a deployment.
     *
     * Answers 200 once the deployment is `cancelled`, including on a repeat, and
     * 202 while a node still has to stop it. Answers 409
     * `DEPLOYMENT_ALREADY_FINISHED` when it already succeeded or failed.
     */
    #[OpenApiResponse(200, 'The deployment is `cancelled`.', type: 'array{data: DeploymentResource}')]
    #[OpenApiResponse(202, 'A node still has to stop the deployment.', type: 'array{data: DeploymentResource}')]
    public function cancel(
        Request $request,
        Project $project,
        Deployment $deployment,
        CancelDeploymentAction $action,
    ): JsonResponse {
        Gate::authorize('cancelDeployment', $project);

        $deployment = $action->handle($deployment, $request->user());

        return (new DeploymentResource($deployment))
            ->response()
            ->setStatusCode($deployment->status === DeploymentStatus::Cancelled ? 200 : 202);
    }

    /**
     * List the events of a deployment.
     *
     * Oldest first, by cursor: pass `meta.next_cursor` as `cursor` for the next page.
     */
    public function events(
        PaginateDeploymentRequest $request,
        Project $project,
        Deployment $deployment,
        GetDeploymentEventAction $action
    ): AnonymousResourceCollection {
        Gate::authorize('view', $project);

        $events = $action->handle(
            deployment: $deployment,
            data: $request->toData(),
        );

        return DeploymentEventResource::collection($events);
    }

    /**
     * List deployment logs.
     *
     * Oldest first by default. `order=desc` starts from the newest line, and
     * the cursor then walks back through older ones.
     */
    public function logs(
        IndexDeploymentLogRequest $request,
        Project $project,
        Deployment $deployment,
        GetDeploymentLogAction $action
    ): AnonymousResourceCollection {
        Gate::authorize('view', $project);

        $logs = $action->handle(
            deployment: $deployment,
            data: $request->toData(),
        );

        return DeploymentLogResource::collection($logs);
    }
}
