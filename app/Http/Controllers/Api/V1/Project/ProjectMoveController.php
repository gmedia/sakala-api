<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Project;

use App\Actions\Project\MoveProjectToWorkspaceAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Project\MoveProjectRequest;
use App\Http\Resources\Api\V1\Project\ProjectResource;
use App\Models\Project;
use App\Models\User;

/**
 * Moving a project out of a class seat into its participant's personal workspace (ADR-026, slice A5).
 */
final class ProjectMoveController extends Controller
{
    /**
     * Move a project from your class seat to your personal workspace.
     *
     * Only the participant who owns the seat, and only into their own personal workspace; anyone else gets `403`.
     * Works whether or not Sakala Learn is switched on, and while the class runs, after it ended, and after the
     * participant was removed, until the seat is deleted. The project keeps its ID, slug, URL, deployments,
     * variables, schedules, and custom domains; the database, bucket, and Valkey store attached to it move along.
     * Nothing changes on the node and the running container keeps serving; the next deployment runs under the
     * personal workspace's limits. The project's links to assignments are released (`moved` for the class staff).
     * Everything moves or nothing does.
     *
     * @scramble-return ProjectResource
     */
    public function __invoke(MoveProjectRequest $request, Project $project, MoveProjectToWorkspaceAction $action): ProjectResource
    {
        /** @var User $user */
        $user = $request->user();

        return ProjectResource::make($action->handle($user, $project));
    }
}
