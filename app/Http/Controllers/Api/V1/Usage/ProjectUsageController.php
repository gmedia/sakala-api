<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Usage;

use App\Actions\Usage\GetProjectUsageAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Usage\ShowProjectUsageRequest;
use App\Http\Resources\Api\V1\Usage\ProjectUsageResource;
use App\Models\Project;

final class ProjectUsageController extends Controller
{
    /**
     * Metered usage of a project per WIB day.
     *
     * Whoever may view the project may read it. 404 while usage metering is off (`usage_metering.enabled` in
     * `GET app/pilot-limits`).
     */
    public function __invoke(ShowProjectUsageRequest $request, Project $project, GetProjectUsageAction $action): ProjectUsageResource
    {
        return new ProjectUsageResource($action->handle($project, $request->period()));
    }
}
