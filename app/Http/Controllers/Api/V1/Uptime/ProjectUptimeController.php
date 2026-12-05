<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Uptime;

use App\Actions\Uptime\GetProjectUptimeAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Uptime\ProjectUptimeResource;
use App\Models\Project;
use Illuminate\Support\Facades\Gate;

final class ProjectUptimeController extends Controller
{
    /**
     * Whether a project's app answers its uptime checks.
     *
     * The agent opens `GET /` of the app from inside its node with the deploy readiness rule (below 500 is up). An app
     * is down after 3 failed checks in a row and up again after 2 answered ones. Owners, members, viewers, and admins
     * may read it. 404 while `SAKALA_UPTIME_ALERTS_ENABLED` is off.
     */
    public function __invoke(Project $project, GetProjectUptimeAction $action): ProjectUptimeResource
    {
        Gate::authorize('view', $project);

        return new ProjectUptimeResource($action->handle($project));
    }
}
