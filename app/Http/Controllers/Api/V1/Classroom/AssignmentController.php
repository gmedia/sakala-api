<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Actions\Assignment\CreateAssignmentAction;
use App\Actions\Assignment\DeleteAssignmentAction;
use App\Actions\Assignment\ReorderAssignmentsAction;
use App\Actions\Assignment\UpdateAssignmentAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Classroom\ReorderAssignmentsRequest;
use App\Http\Requests\Api\V1\Classroom\StoreAssignmentRequest;
use App\Http\Requests\Api\V1\Classroom\UpdateAssignmentRequest;
use App\Http\Resources\Api\V1\Classroom\AssignmentResource;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * A class's assignments (ADR-026, slice A3). Teachers manage them; teachers and mentors read them. 404 while
 * `SAKALA_LEARN_ENABLED` is off.
 */
final class AssignmentController extends Controller
{
    /**
     * The class's assignments in their order, for its teachers and mentors. Participants use
     * `GET app/classrooms/{classroom}/me/assignments`.
     */
    public function index(Classroom $classroom): AnonymousResourceCollection
    {
        Gate::authorize('view', $classroom);

        return AssignmentResource::collection($classroom->assignments()->get());
    }

    /** Add an assignment at the end of the class's list. Teachers only, while the class runs. */
    public function store(StoreAssignmentRequest $request, Classroom $classroom, CreateAssignmentAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return (new AssignmentResource($action->handle($user, $classroom, $request->toData())))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Put the class's assignments in a new order: every assignment ID exactly once. Teachers only.
     *
     * @status 204
     */
    public function reorder(ReorderAssignmentsRequest $request, Classroom $classroom, ReorderAssignmentsAction $action): Response
    {
        /** @var User $user */
        $user = $request->user();
        $action->handle($user, $classroom, $request->assignmentIds());

        return response()->noContent();
    }

    /**
     * An assignment, for the class's teachers, mentors, and active participants.
     *
     * @scramble-return AssignmentResource
     */
    public function show(Assignment $assignment): AssignmentResource
    {
        Gate::authorize('view', $assignment);

        return new AssignmentResource($assignment);
    }

    /**
     * Change an assignment. Teachers only, while the class runs. Submissions already made keep their `late`.
     *
     * @scramble-return AssignmentResource
     */
    public function update(UpdateAssignmentRequest $request, Assignment $assignment, UpdateAssignmentAction $action): AssignmentResource
    {
        /** @var User $user */
        $user = $request->user();

        return new AssignmentResource($action->handle($user, $assignment, $request->toData()));
    }

    /**
     * Delete an assignment with its submissions and checks; the linked projects stay. Teachers only, also after
     * the class ended.
     *
     * @status 204
     */
    public function destroy(Request $request, Assignment $assignment, DeleteAssignmentAction $action): Response
    {
        Gate::authorize('update', $assignment);

        /** @var User $user */
        $user = $request->user();
        $action->handle($user, $assignment);

        return response()->noContent();
    }
}
