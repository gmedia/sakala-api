<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\GetAdminWorkspaceCollectionAction;
use App\Actions\Admin\GetAdminWorkspaceDetailAction;
use App\Actions\Usage\GetWorkspaceUsageAction;
use App\Actions\Workspace\AssignLimitProfileAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\AssignLimitProfileRequest;
use App\Http\Requests\Api\V1\Admin\IndexAdminWorkspaceRequest;
use App\Http\Requests\Api\V1\Admin\ShowAdminWorkspaceUsageRequest;
use App\Http\Resources\Api\V1\Admin\AdminWorkspaceDetailResource;
use App\Http\Resources\Api\V1\Admin\AdminWorkspaceResource;
use App\Http\Resources\Api\V1\Usage\WorkspaceUsageResource;
use App\Http\Resources\Api\V1\Workspace\WorkspaceQuotasResource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceQuotaGauges;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class WorkspaceController extends Controller
{
    /**
     * Personal and team workspaces, newest first.
     */
    public function index(IndexAdminWorkspaceRequest $request, GetAdminWorkspaceCollectionAction $action): AnonymousResourceCollection
    {
        return AdminWorkspaceResource::collection($action->handle($request->toData()));
    }

    /**
     * A workspace with its members, projects, effective limits, and usage.
     */
    public function show(Workspace $workspace, GetAdminWorkspaceDetailAction $action): AdminWorkspaceDetailResource
    {
        return new AdminWorkspaceDetailResource($action->handle($workspace));
    }

    /**
     * Metered usage of any workspace, shaped like `GET app/workspaces/{workspace}/usage`. 404 while usage metering is off.
     */
    public function usage(ShowAdminWorkspaceUsageRequest $request, Workspace $workspace, GetWorkspaceUsageAction $action): WorkspaceUsageResource
    {
        return new WorkspaceUsageResource($action->handle($workspace, $request->period()));
    }

    /**
     * What any workspace uses now of each of its limits, shaped like `GET app/workspaces/{workspace}/quotas`.
     */
    public function quotas(Workspace $workspace, WorkspaceQuotaGauges $gauges): WorkspaceQuotasResource
    {
        return WorkspaceQuotasResource::of($workspace->id, $gauges->for($workspace));
    }

    /**
     * Attach a limit profile, or `null` to return to the default of the workspace type.
     *
     * Limits already reached are not undone; a lower limit only stops new projects and deployments.
     */
    public function assignLimitProfile(AssignLimitProfileRequest $request, Workspace $workspace, AssignLimitProfileAction $action): AdminWorkspaceResource
    {
        /** @var User $admin */
        $admin = $request->user();

        $workspace = $action->handle($admin, $workspace, $request->limitProfile(), $request->reason());

        return new AdminWorkspaceResource($workspace->load(['limitProfile', 'personalUser:id,name,username'])->loadCount(['members', 'projects']));
    }
}
