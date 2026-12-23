<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Workspace;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Workspace\WorkspaceQuotasResource;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceQuotaGauges;
use Illuminate\Support\Facades\Gate;

final class WorkspaceQuotaController extends Controller
{
    /**
     * What the workspace uses now of each of its limits.
     *
     * Any member may read it, like `GET app/pilot-limits`, whose figures these are. Works with usage metering off.
     */
    public function __invoke(Workspace $workspace, WorkspaceQuotaGauges $gauges): WorkspaceQuotasResource
    {
        Gate::authorize('view', $workspace);

        return WorkspaceQuotasResource::of($workspace->id, $gauges->for($workspace));
    }
}
