<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Classroom\AssignmentSnapshotResource;
use App\Models\AssignmentSnapshot;
use App\Models\Classroom;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Deadline snapshots of a class's assignments (ADR-026, slice A6), for its teachers and mentors. Counts only.
 * 404 while `SAKALA_LEARN_ENABLED` is off.
 */
final class AssignmentSnapshotController extends Controller
{
    /**
     * Every snapshot of the class, earliest deadline first, including those of assignments deleted since. An
     * assignment has none until its `due_at` has passed and the next sweep (every minute) has counted.
     */
    public function index(Classroom $classroom): AnonymousResourceCollection
    {
        Gate::authorize('view', $classroom);

        $snapshots = AssignmentSnapshot::query()
            ->where('classroom_id', $classroom->id)
            ->orderBy('due_at')
            ->orderBy('id')
            ->get();

        return AssignmentSnapshotResource::collection($snapshots);
    }
}
