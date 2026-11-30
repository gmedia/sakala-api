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

/**
 * Reading a class link without a session, and joining through it with one
 * (ADR-026). A wrong, replaced, revoked, or expired token answers
 * `404 CLASSROOM_INVITE_INVALID` in every case.
 */
final class ClassroomInviteController extends Controller
{
    /**
     * Read the class behind a link without a session and without joining: the class and host names, the teachers'
     * names, whether it asks for a student number, and when the link expires. Rate limited per IP.
     *
     * @unauthenticated
     *
     * @scramble-return ClassroomInviteResource
     */
    public function show(string $token, ShowClassroomInviteAction $action): ClassroomInviteResource
    {
        return new ClassroomInviteResource($action->handle($token));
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
