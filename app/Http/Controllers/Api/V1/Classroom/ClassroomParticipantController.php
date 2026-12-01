<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Actions\Classroom\RemoveClassroomParticipantAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Classroom\ListClassroomParticipantsRequest;
use App\Http\Resources\Api\V1\Classroom\ClassroomParticipantResource;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The class roster for its teachers and mentors (ADR-026): participants and invitations.
 */
final class ClassroomParticipantController extends Controller
{
    /**
     * The class roster, in the order rows were added: participants who joined through the link and invitations
     * from CSV rosters, with the account that accepted each one. Paginated (`page`, `per_page` 1 to 100, default
     * 25). Student numbers only when the class asks for them; never the account's email address.
     */
    public function index(ListClassroomParticipantsRequest $request, Classroom $classroom): AnonymousResourceCollection
    {
        $state = $request->state();

        $page = ClassroomEnrollment::query()
            ->where('classroom_id', $classroom->id)
            ->when($state !== null, fn ($query) => $query->inState($state))
            ->with(['user:id,name,username', 'user.oauthAccounts:id,user_id,provider,provider_username'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate(perPage: $request->pageSize(), page: $request->pageNumber())
            ->withQueryString();

        $page->getCollection()->each(fn (ClassroomEnrollment $enrollment) => $enrollment->setRelation('classroom', $classroom));

        return ClassroomParticipantResource::collection($page);
    }

    /**
     * Remove a participant from the class. Teachers only; `{enrollment}` must be an active participant of this class
     * (anything else is `404`).
     *
     * For that seat alone it is as if the class ended: the row becomes `removed`, the seat's running projects sleep,
     * deploys and new projects there are refused with `409 CLASSROOM_PARTICIPANT_REMOVED`, and the participant is
     * told by notification and email. They can still wake a project and move it to their personal workspace until
     * `seat_deletes_at` (14 days, or the class's `purge_at` if sooner), when the seat and its projects are deleted.
     * The place in the class is free at once. Staff keep reading the seat until then.
     */
    public function destroy(Request $request, Classroom $classroom, ClassroomEnrollment $enrollment, RemoveClassroomParticipantAction $action): ClassroomParticipantResource
    {
        Gate::authorize('update', $classroom);

        /** @var User $user */
        $user = $request->user();
        $removed = $action->handle($user, $classroom, $enrollment);
        $removed->load(['user:id,name,username', 'user.oauthAccounts:id,user_id,provider,provider_username']);

        return new ClassroomParticipantResource($removed);
    }
}
