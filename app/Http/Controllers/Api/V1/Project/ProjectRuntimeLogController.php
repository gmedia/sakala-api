<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Project;

use App\Actions\Deployment\SearchRuntimeLogsAction;
use App\Exceptions\Deployment\LogSearchTooBroadException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Project\SearchRuntimeLogsRequest;
use App\Http\Resources\Api\V1\Project\RuntimeLogSearchResource;
use App\Models\Project;

final class ProjectRuntimeLogController extends Controller
{
    /**
     * Search what a project's running containers printed.
     *
     * Runtime lines of every deployment of the project, newest first, within a window of at most 7 days inside the
     * retention. Lines over the project's daily budget were not stored; `meta.today` shows the budget. 404 while
     * `SAKALA_RUNTIME_LOG_SEARCH_ENABLED` is off.
     *
     * @throws LogSearchTooBroadException
     */
    public function __invoke(
        Project $project,
        SearchRuntimeLogsRequest $request,
        SearchRuntimeLogsAction $action,
    ): RuntimeLogSearchResource {
        return new RuntimeLogSearchResource($action->handle($project, $request->toData()));
    }
}
