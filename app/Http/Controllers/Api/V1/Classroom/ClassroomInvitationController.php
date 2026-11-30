<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Actions\Classroom\ResendClassroomInvitationAction;
use App\Actions\Classroom\RevokeClassroomInvitationAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Classroom\ClassroomParticipantResource;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Invitations from a CSV roster that are not accepted yet, live or expired (ADR-026). Teachers only. An accepted
 * row, or a row of another class, is a 404.
 */
final class ClassroomInvitationController extends Controller
{
    /**
     * Send an invitation again with a new token, valid 14 days; the old token stops working. An expired invitation
     * takes a place again, so it needs a free one. `503 EMAIL_DELIVERY_UNAVAILABLE` while the installation cannot
     * send email.
     *
     * @scramble-return ClassroomParticipantResource
     */
    public function resend(Request $request, Classroom $classroom, ClassroomEnrollment $invitation, ResendClassroomInvitationAction $action): ClassroomParticipantResource
    {
        Gate::authorize('update', $classroom);

        /** @var User $user */
        $user = $request->user();

        return new ClassroomParticipantResource($action->handle($user, $classroom, $invitation)->setRelation('classroom', $classroom));
    }

    /**
     * Take back an invitation: its token stops working, its place is free, and its name, address, and student
     * number are deleted.
     *
     * @status 204
     */
    public function destroy(Request $request, Classroom $classroom, ClassroomEnrollment $invitation, RevokeClassroomInvitationAction $action): Response
    {
        Gate::authorize('update', $classroom);

        /** @var User $user */
        $user = $request->user();
        $action->handle($user, $classroom, $invitation);

        return response()->noContent();
    }
}
