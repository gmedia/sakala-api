<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Actions\Classroom\AddClassroomStaffAction;
use App\Actions\Classroom\ChangeClassroomStaffRoleAction;
use App\Actions\Classroom\RemoveClassroomStaffAction;
use App\Enums\ClassroomStaffRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Classroom\StoreClassroomStaffRequest;
use App\Http\Requests\Api\V1\Classroom\UpdateClassroomStaffRequest;
use App\Http\Resources\Api\V1\Classroom\ClassroomStaffResource;
use App\Models\Classroom;
use App\Models\ClassroomStaff;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Teachers and mentors of a class (ADR-026). Staff read the list; teachers add, change, and remove staff. Every
 * staff member is a viewer of every class seat; adding and removing changes that in the same request.
 */
final class ClassroomStaffController extends Controller
{
    /**
     * The class's teachers and mentors, teachers first, oldest first. No email addresses.
     */
    public function index(Classroom $classroom): AnonymousResourceCollection
    {
        Gate::authorize('view', $classroom);

        $staff = $classroom->staff()
            ->with('user')
            ->orderByRaw('case when role = ? then 0 else 1 end', [ClassroomStaffRole::Teacher->value])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return ClassroomStaffResource::collection($staff);
    }

    /**
     * Add a teacher or mentor from the class's team. They can read every participant's class seat right away.
     * Teachers only.
     */
    public function store(StoreClassroomStaffRequest $request, Classroom $classroom, AddClassroomStaffAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return (new ClassroomStaffResource($action->handle($user, $classroom, $request->userId(), $request->role())))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Make a mentor a teacher or a teacher a mentor. Teachers only.
     *
     * @scramble-return ClassroomStaffResource
     */
    public function update(UpdateClassroomStaffRequest $request, Classroom $classroom, ClassroomStaff $staff, ChangeClassroomStaffRoleAction $action): ClassroomStaffResource
    {
        /** @var User $user */
        $user = $request->user();

        return new ClassroomStaffResource($action->handle($user, $classroom, $staff, $request->role())->load('user'));
    }

    /**
     * Take a teacher or mentor off the class, the caller included. Their access to the class seats ends at once.
     * Teachers only; the last teacher cannot be removed.
     *
     * @status 204
     */
    public function destroy(Request $request, Classroom $classroom, ClassroomStaff $staff, RemoveClassroomStaffAction $action): Response
    {
        Gate::authorize('update', $classroom);

        /** @var User $user */
        $user = $request->user();
        $action->handle($user, $classroom, $staff);

        return response()->noContent();
    }
}
