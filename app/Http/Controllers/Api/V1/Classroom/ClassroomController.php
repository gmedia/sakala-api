<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Actions\Classroom\CreateClassroomAction;
use App\Actions\Classroom\DeleteClassroomAction;
use App\Actions\Classroom\EndClassroomAction;
use App\Actions\Classroom\UpdateClassroomAction;
use App\Exceptions\Classroom\ClassroomEndedByAdminException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Classroom\StoreClassroomRequest;
use App\Http\Requests\Api\V1\Classroom\UpdateClassroomRequest;
use App\Http\Resources\Api\V1\Classroom\ClassroomResource;
use App\Models\Classroom;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Classes of a team workspace (ADR-026). 404 while `SAKALA_LEARN_ENABLED` is off.
 */
final class ClassroomController extends Controller
{
    /**
     * The workspace's classes, newest first, for any of its members. `role` says whether the caller teaches or
     * mentors each one; members who are neither see the class and its participant count only. Whether the
     * workspace may create one more is in `learn` of `GET app/pilot-limits`.
     */
    public function index(Request $request, Workspace $workspace): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', [Classroom::class, $workspace]);

        /** @var User $user */
        $user = $request->user();

        $classrooms = Classroom::query()
            ->where('host_workspace_id', $workspace->id)
            ->withParticipantsCount()
            ->with(['staff' => fn (HasMany $staff) => $staff->where('user_id', $user->id)])
            ->latest()
            ->orderBy('id')
            ->get()
            ->each(fn (Classroom $classroom) => $classroom->setRelation('host', $workspace));

        return ClassroomResource::collection($classrooms);
    }

    /**
     * Create a class on a team whose limit profile allows one more, with the caller as its teacher. Owners and
     * members of the team only.
     */
    public function store(StoreClassroomRequest $request, Workspace $workspace, CreateClassroomAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $classroom = $action->handle($user, $workspace, $request->toData());

        return (new ClassroomResource($classroom->setRelation('host', $workspace)))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * A class, for its teachers and mentors.
     *
     * @scramble-return ClassroomResource
     */
    public function show(Classroom $classroom): ClassroomResource
    {
        Gate::authorize('view', $classroom);

        return new ClassroomResource($classroom);
    }

    /**
     * Delete a class nobody takes part in, with its staff and the empty seats of removed participants. Teachers only. Its team can then be deleted. A removed seat that still holds something keeps its `seat_deletes_at`, and the class waits for it.
     *
     * @status 204
     */
    public function destroy(Request $request, Classroom $classroom, DeleteClassroomAction $action): Response
    {
        Gate::authorize('update', $classroom);

        /** @var User $user */
        $user = $request->user();
        $action->handle($user, $classroom);

        return response()->noContent();
    }

    /**
     * Change a class's name, end date, archive days, or whether it asks for a student number. Teachers only. A class
     * an admin ended keeps its end date (`409 CLASSROOM_ENDED_BY_ADMIN`).
     *
     * @throws ClassroomEndedByAdminException
     *
     * A new `ends_at` on an `archived` class brings it back to `active` (its projects stay asleep until woken or
     * deployed; make a new class link). New `archive_days` on an `archived` class moves `purge_at`, which must stay
     * in the future. A `purged` class answers `409 CLASSROOM_PURGED`.
     *
     * @scramble-return ClassroomResource
     */
    public function update(UpdateClassroomRequest $request, Classroom $classroom, UpdateClassroomAction $action): ClassroomResource
    {
        /** @var User $user */
        $user = $request->user();

        return new ClassroomResource($action->handle($user, $classroom, $request->toData()));
    }

    /**
     * End a class now, before its `ends_at`. Teachers only.
     *
     * Does what the sweep does at `ends_at`: status `archived`, `ends_at` now, `purge_at` `archive_days` from now,
     * the class link cleared, every running project in the seats put to sleep, deploys and new projects there
     * refused with `409 CLASSROOM_ARCHIVED`, and each participant told by notification and email. Projects can
     * still be woken for review and moved to the participant's personal workspace until `purge_at`. Bring it back
     * with a later `ends_at` (`PATCH`).
     *
     * @scramble-return ClassroomResource
     */
    public function end(Request $request, Classroom $classroom, EndClassroomAction $action): ClassroomResource
    {
        Gate::authorize('update', $classroom);

        /** @var User $user */
        $user = $request->user();

        return new ClassroomResource($action->handle($user, $classroom));
    }
}
