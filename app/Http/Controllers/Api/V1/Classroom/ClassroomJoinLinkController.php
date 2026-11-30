<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Actions\Classroom\CreateClassroomJoinLinkAction;
use App\Actions\Classroom\RevokeClassroomJoinLinkAction;
use App\Actions\Classroom\ShowClassroomJoinLinkAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Classroom\ClassroomJoinLinkResource;
use App\Models\Classroom;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The class link (ADR-026): one per class, valid 14 days. Teachers only.
 */
final class ClassroomJoinLinkController extends Controller
{
    /**
     * The class link that works now, for its teachers to copy again.
     *
     * @scramble-return ClassroomJoinLinkResource
     */
    public function show(Classroom $classroom, ShowClassroomJoinLinkAction $action): ClassroomJoinLinkResource
    {
        Gate::authorize('update', $classroom);

        return new ClassroomJoinLinkResource($action->handle($classroom));
    }

    /**
     * Make a new class link. It replaces the current one, which stops working at once.
     */
    public function store(Request $request, Classroom $classroom, CreateClassroomJoinLinkAction $action): JsonResponse
    {
        Gate::authorize('update', $classroom);

        /** @var User $user */
        $user = $request->user();

        return (new ClassroomJoinLinkResource($action->handle($user, $classroom)))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Stop the class link. `204` also when there is none.
     *
     * @status 204
     */
    public function destroy(Request $request, Classroom $classroom, RevokeClassroomJoinLinkAction $action): Response
    {
        Gate::authorize('update', $classroom);

        /** @var User $user */
        $user = $request->user();
        $action->handle($user, $classroom);

        return response()->noContent();
    }
}
