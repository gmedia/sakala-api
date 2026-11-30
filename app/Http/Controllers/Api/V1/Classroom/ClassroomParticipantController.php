<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Classroom\ListClassroomParticipantsRequest;
use App\Http\Resources\Api\V1\Classroom\ClassroomParticipantResource;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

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
}
