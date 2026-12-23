<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Usage;

use App\Actions\Usage\GetWorkspaceUsageAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Usage\ShowWorkspaceUsageRequest;
use App\Http\Resources\Api\V1\Usage\WorkspaceUsageResource;
use App\Models\Workspace;

final class WorkspaceUsageController extends Controller
{
    /**
     * Metered usage of a workspace per WIB day, and per project over the period.
     *
     * Any member may read it. 404 while usage metering is off (`usage_metering.enabled` in `GET app/pilot-limits`).
     */
    public function __invoke(ShowWorkspaceUsageRequest $request, Workspace $workspace, GetWorkspaceUsageAction $action): WorkspaceUsageResource
    {
        return new WorkspaceUsageResource($action->handle($workspace, $request->period()));
    }
}
