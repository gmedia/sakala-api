<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Actions\Classroom\JoinClassroomAction;
use App\Actions\Classroom\ShowClassroomInviteAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Classroom\JoinClassroomRequest;
use App\Http\Resources\Api\V1\Classroom\ClassroomEnrollmentResource;
use App\Http\Resources\Api\V1\Classroom\ClassroomInviteResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reading and using a class link (ADR-026), for any signed-in account.
 * A wrong, replaced, revoked, or expired token answers
 * `404 CLASSROOM_INVITE_INVALID` in every case.
 */
final class ClassroomInviteController extends Controller
{
    /**
     * Read the class behind a link without joining: its name, end date, host, and teachers, whether it asks for a
     * student number, and whether joining would succeed now (`can_join`, `join_error_code`).
     *
     * @scramble-return ClassroomInviteResource
     */
    public function show(Request $request, string $token, ShowClassroomInviteAction $action): ClassroomInviteResource
    {
        /** @var User $user */
        $user = $request->user();

        return new ClassroomInviteResource($action->handle($user, $token));
    }

    /**
     * Join the class: needs a verified account email. Makes the caller's class seat, a workspace they own where the
     * class staff are viewers, under the class's seat limits.
     */
    public function accept(JoinClassroomRequest $request, string $token, JoinClassroomAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return (new ClassroomEnrollmentResource($action->handle($user, $token, $request->studentNumber())))
            ->response()
            ->setStatusCode(201);
    }
}
