<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Actions\Assignment\RequestAssignmentChecksAction;
use App\Data\Learn\AssignmentParticipantRowData;
use App\Enums\ClassroomEnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Classroom\ListAssignmentParticipantsRequest;
use App\Http\Requests\Api\V1\Classroom\RequestAssignmentChecksRequest;
use App\Http\Resources\Api\V1\Classroom\AssignmentCheckRequestResource;
use App\Http\Resources\Api\V1\Classroom\AssignmentCheckResource;
use App\Http\Resources\Api\V1\Classroom\AssignmentParticipantResource;
use App\Http\Resources\Api\V1\Classroom\AssignmentSummaryResource;
use App\Models\Assignment;
use App\Models\AssignmentCheck;
use App\Models\AssignmentSubmission;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Services\Learn\AssignmentProgress;
use App\Services\Learn\AssignmentRules;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;

/**
 * How a class is doing on an assignment, for its teachers and mentors (ADR-026, design section 6): the summary,
 * every participant's progress, their checks, and "Periksa ulang". The host's owners who are not staff get 403.
 */
final class AssignmentProgressController extends Controller
{
    /**
     * Active participants per status and the most frequent failure categories. Worked out when read; nothing
     * here is stored.
     *
     * @scramble-return AssignmentSummaryResource
     */
    public function summary(Assignment $assignment, AssignmentProgress $progress): AssignmentSummaryResource
    {
        Gate::authorize('viewProgress', $assignment);

        return new AssignmentSummaryResource($progress->summarize($assignment, $progress->participantsOf($assignment)));
    }

    /**
     * Every active participant with their progress, in the order they joined. Paginated (`page`, `per_page` 1 to
     * 100, default 25); `status` keeps one status. Never an account's email address.
     */
    public function participants(ListAssignmentParticipantsRequest $request, Assignment $assignment, AssignmentProgress $progress): AnonymousResourceCollection
    {
        $status = $request->status();
        $classroom = $assignment->classroom;
        $rows = array_values(array_filter(
            $progress->participantsOf($assignment),
            fn (AssignmentParticipantRowData $row): bool => $status === null || $row->progress->status === $status,
        ));

        foreach ($rows as $row) {
            $row->enrollment->setRelation('classroom', $classroom);
        }

        $page = new LengthAwarePaginator(
            array_slice($rows, ($request->pageNumber() - 1) * $request->pageSize(), $request->pageSize()),
            count($rows),
            $request->pageSize(),
            $request->pageNumber(),
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return AssignmentParticipantResource::collection($page);
    }

    /**
     * One active participant with their progress, the same row as in the list, for refreshing one row or opening a
     * participant's page directly. `{enrollment}` must be an active participant of the assignment's class; any
     * other ID is the generic 404.
     *
     * @scramble-return AssignmentParticipantResource
     */
    public function participant(Assignment $assignment, string $enrollment, AssignmentProgress $progress): AssignmentParticipantResource
    {
        Gate::authorize('viewProgress', $assignment);

        $row = $progress->participantOf($assignment, $enrollment) ?? throw (new ModelNotFoundException)->setModel(ClassroomEnrollment::class, [$enrollment]);
        $row->enrollment->setRelation('classroom', $assignment->classroom);

        return new AssignmentParticipantResource($row);
    }

    /**
     * The newest checks of one participant on this assignment, newest first (at most 20 are kept).
     * `{enrollment}` must belong to the assignment's class.
     */
    public function participantChecks(Assignment $assignment, string $enrollment): AnonymousResourceCollection
    {
        Gate::authorize('viewProgress', $assignment);

        $row = ClassroomEnrollment::query()->where('classroom_id', $assignment->classroom_id)->whereKey($enrollment)->firstOrFail();
        $submission = AssignmentSubmission::query()->where('assignment_id', $assignment->id)->where('enrollment_id', $row->id)->first();

        return AssignmentCheckResource::collection(self::checksOf($submission));
    }

    /**
     * "Periksa ulang": check one participant (`enrollment_id`) or every active participant again. Only running
     * projects get a request, queued and answered later in the participant's checks; sleeping and other
     * projects are skipped without one, so nothing is woken. Limited per project and per class.
     *
     * @status 202
     */
    public function check(RequestAssignmentChecksRequest $request, Assignment $assignment, RequestAssignmentChecksAction $action): JsonResponse
    {
        $only = $request->enrollmentId() === null
            ? null
            : ClassroomEnrollment::query()
                ->where('classroom_id', $assignment->classroom_id)
                ->whereKey($request->enrollmentId())
                ->where('status', ClassroomEnrollmentStatus::Active)
                ->firstOrFail();

        /** @var User $user */
        $user = $request->user();

        return AssignmentCheckRequestResource::collection($action->handle($user, $assignment, $only))
            ->response()
            ->setStatusCode(202);
    }

    /** @return iterable<int, AssignmentCheck> */
    public static function checksOf(?AssignmentSubmission $submission): iterable
    {
        return $submission === null
            ? []
            : AssignmentCheck::query()->where('submission_id', $submission->id)->orderByDesc('id')->limit(AssignmentRules::CHECKS_KEPT)->get();
    }
}
