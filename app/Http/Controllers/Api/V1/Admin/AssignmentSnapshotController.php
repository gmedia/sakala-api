<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\GetAdminAssignmentSnapshotsAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\IndexAdminAssignmentSnapshotRequest;
use App\Http\Resources\Api\V1\Admin\AdminAssignmentSnapshotTotalsResource;
use App\Http\Resources\Api\V1\Classroom\AssignmentSnapshotResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Deadline snapshots across every class, the pilot metric (ADR-026, design section 13). Counts only. Available
 * whatever `SAKALA_LEARN_ENABLED` says.
 */
final class AssignmentSnapshotController extends Controller
{
    /** Snapshots of every class, newest deadline first, with filters; deleted classes' snapshots included. */
    public function index(IndexAdminAssignmentSnapshotRequest $request, GetAdminAssignmentSnapshotsAction $action): AnonymousResourceCollection
    {
        return AssignmentSnapshotResource::collection($action->page($request->toData()));
    }

    /**
     * The snapshots matched by the same filters, added up. `page` and `per_page` are ignored.
     *
     * @scramble-return AdminAssignmentSnapshotTotalsResource
     */
    public function totals(IndexAdminAssignmentSnapshotRequest $request, GetAdminAssignmentSnapshotsAction $action): AdminAssignmentSnapshotTotalsResource
    {
        return new AdminAssignmentSnapshotTotalsResource($action->totals($request->toData()));
    }
}
