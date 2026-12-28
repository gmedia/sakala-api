<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Project;

use App\Actions\Abuse\GetSuspensionAppealCollectionAction;
use App\Actions\Abuse\SubmitSuspensionAppealAction;
use App\Exceptions\Abuse\AppealAlreadyOpenException;
use App\Exceptions\Abuse\AppealNotAvailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Abuse\SubmitSuspensionAppealRequest;
use App\Http\Resources\Api\V1\Abuse\SuspensionAppealResource;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/** Appeals against a suspension (docs/ABUSE.md). `404` while `SAKALA_ABUSE_REPORTS_ENABLED` is off. */
final class SuspensionAppealController extends Controller
{
    /** The project's appeals, newest first, at most 20. For its owners and members. */
    public function index(Project $project, GetSuspensionAppealCollectionAction $action): AnonymousResourceCollection
    {
        Gate::authorize('update', $project);

        return SuspensionAppealResource::collection($action->handle($project));
    }

    /**
     * Appeal the current suspension, as an owner or member of the project's workspace. One at a time per suspension;
     * after an admin upheld it, another can be sent. The answer comes as a notification and by email.
     *
     * @throws AppealAlreadyOpenException
     * @throws AppealNotAvailableException
     */
    public function store(SubmitSuspensionAppealRequest $request, Project $project, SubmitSuspensionAppealAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return (new SuspensionAppealResource($action->handle($user, $project, $request->message())->load(['appellant:id,name', 'suspension'])))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
