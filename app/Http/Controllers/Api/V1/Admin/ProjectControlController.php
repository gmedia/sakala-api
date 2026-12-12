<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\ReconcileProjectAction;
use App\Actions\Admin\StopProjectAction;
use App\Actions\Admin\SuspendProjectAction;
use App\Actions\Admin\UnsuspendProjectAction;
use App\Exceptions\Runtime\StaticFilesNoContainerException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\ReconcileProjectRequest;
use App\Http\Requests\Api\V1\Admin\StopProjectRequest;
use App\Http\Requests\Api\V1\Admin\SuspendProjectRequest;
use App\Http\Requests\Api\V1\Admin\UnsuspendProjectRequest;
use App\Http\Resources\Api\V1\Admin\ProjectControlResource;
use App\Models\Project;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Http\JsonResponse;

final class ProjectControlController extends Controller
{
    // Untuk Testing
    #[HeaderParameter(
        'Idempotency-Key',
        description: 'Unique key used to safely retry a deployment request.',
        type: 'string',
        example: '550e8400-e29b-41d4-a716-446655440000',
    )]
    /**
     * Stop a project.
     */
    public function stop(
        StopProjectRequest $request,
        Project $project,
        StopProjectAction $action,
    ): JsonResponse {
        $result = $action->handle(
            project: $project,
            user: $request->user(),
            data: $request->toData(),
        );

        return (new ProjectControlResource($result))
            ->response()
            ->setStatusCode(202);
    }

    #[HeaderParameter(
        'Idempotency-Key',
        description: 'Unique key used to safely retry a deployment request.',
        type: 'string',
        example: '550e8400-e29b-41d4-a716-446655440000',
    )]
    /**
     * Suspend a project.
     */
    public function suspend(
        SuspendProjectRequest $request,
        Project $project,
        SuspendProjectAction $action,
    ): JsonResponse {
        $result = $action->handle(
            project: $project,
            user: $request->user(),
            data: $request->toData(),
        );

        return (new ProjectControlResource($result))
            ->response()
            ->setStatusCode(202);
    }

    #[HeaderParameter(
        'Idempotency-Key',
        description: 'Unique key used to safely retry the unsuspend request.',
        type: 'string',
        example: '550e8400-e29b-41d4-a716-446655440000',
    )]
    /**
     * Lift a suspension. The workload does not restart: the owner deploys again.
     */
    public function unsuspend(
        UnsuspendProjectRequest $request,
        Project $project,
        UnsuspendProjectAction $action,
    ): JsonResponse {
        $result = $action->handle(
            project: $project,
            user: $request->user(),
            data: $request->toData(),
        );

        return (new ProjectControlResource($result))
            ->response()
            ->setStatusCode(202);
    }

    #[HeaderParameter(
        'Idempotency-Key',
        description: 'Unique key used to safely retry the reconciliation request.',
        type: 'string',
        example: '550e8400-e29b-41d4-a716-446655440000',
    )]
    /**
     * Ask the serving node to reconcile the project's workload.
     *
     * A static site the node serves without a container (`serving_mode: files`) has no workload to reconcile:
     * 409 `STATIC_FILES_NO_CONTAINER`, and nothing is queued. The other 409 answers (suspended project,
     * reconciliation or deployment in progress, no deployment to target, reused `Idempotency-Key`) carry only
     * `message`, without `code`.
     *
     * @throws StaticFilesNoContainerException
     */
    public function reconcile(
        ReconcileProjectRequest $request,
        Project $project,
        ReconcileProjectAction $action,
    ): JsonResponse {
        $result = $action->handle(
            project: $project,
            user: $request->user(),
            data: $request->toData(),
        );

        return (new ProjectControlResource($result))
            ->response()
            ->setStatusCode(202);
    }
}
