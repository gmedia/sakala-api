<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Actions\Assignment\LinkAssignmentProjectAction;
use App\Actions\Assignment\SubmitAssignmentAction;
use App\Data\Learn\AssignmentProgressData;
use App\Data\Learn\ParticipantAssignmentData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Classroom\LinkAssignmentProjectRequest;
use App\Http\Resources\Api\V1\Classroom\AssignmentCheckResource;
use App\Http\Resources\Api\V1\Classroom\AssignmentProgressResource;
use App\Http\Resources\Api\V1\Classroom\ParticipantAssignmentResource;
use App\Models\Assignment;
use App\Models\AssignmentSubmission;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Services\Learn\AssignmentProgress;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * A participant's own assignments (ADR-026, slice A3): the list with their progress, linking a project from their
 * own class seat, "Kumpulkan", and their checks. Only the caller's own enrollment is ever read; no endpoint here
 * takes another participant's ID.
 */
final class ParticipantAssignmentController extends Controller
{
    /** The class's assignments in their order, each with the caller's own progress. Active participants only. */
    public function index(Request $request, Classroom $classroom, AssignmentProgress $progress): AnonymousResourceCollection
    {
        Gate::authorize('participate', $classroom);

        $enrollment = $this->enrollmentOf($request, $classroom->id);
        $assignments = $classroom->assignments()->get();
        $submissions = AssignmentSubmission::query()
            ->where('enrollment_id', $enrollment->id)
            ->whereIn('assignment_id', $assignments->modelKeys())
            ->get();
        $byId = $progress->forSubmissions($submissions);
        $byAssignment = $submissions->keyBy('assignment_id');

        return ParticipantAssignmentResource::collection($assignments->map(function (Assignment $assignment) use ($byAssignment, $byId): ParticipantAssignmentData {
            $submission = $byAssignment->get($assignment->id);

            return new ParticipantAssignmentData($assignment, $submission === null ? AssignmentProgressData::notStarted() : $byId[$submission->id]);
        }));
    }

    /**
     * The caller's own progress on the assignment: `not_started` with nulls until a project is linked.
     *
     * @scramble-return AssignmentProgressResource
     */
    public function show(Request $request, Assignment $assignment, AssignmentProgress $progress): AssignmentProgressResource
    {
        Gate::authorize('submit', $assignment);

        return $this->progressOf($request, $assignment, $progress);
    }

    /**
     * Link a project in the caller's own class seat to the assignment. A project serves one assignment; linking
     * another project clears a submission already made.
     *
     * @scramble-return AssignmentProgressResource
     */
    public function link(LinkAssignmentProjectRequest $request, Assignment $assignment, LinkAssignmentProjectAction $action, AssignmentProgress $progress): AssignmentProgressResource
    {
        /** @var User $user */
        $user = $request->user();
        $action->handle($user, $assignment, $request->projectId());

        return $this->progressOf($request, $assignment, $progress);
    }

    /**
     * "Kumpulkan": record the linked project's deployment now (the newest still queued or building, else the
     * active one), its commit, and the time. Taken whatever the last check said; after `due_at` only when the
     * assignment `allows_late`, and marked `late`. Submitting again overwrites it.
     *
     * @scramble-return AssignmentProgressResource
     */
    public function submit(Request $request, Assignment $assignment, SubmitAssignmentAction $action, AssignmentProgress $progress): AssignmentProgressResource
    {
        Gate::authorize('submit', $assignment);

        /** @var User $user */
        $user = $request->user();
        $action->handle($user, $assignment);

        return $this->progressOf($request, $assignment, $progress);
    }

    /** The caller's own checks on the assignment, newest first (at most 20 are kept). */
    public function checks(Request $request, Assignment $assignment): AnonymousResourceCollection
    {
        Gate::authorize('submit', $assignment);

        return AssignmentCheckResource::collection(AssignmentProgressController::checksOf($this->submissionOf($request, $assignment)));
    }

    private function progressOf(Request $request, Assignment $assignment, AssignmentProgress $progress): AssignmentProgressResource
    {
        $submission = $this->submissionOf($request, $assignment);

        return new AssignmentProgressResource($submission === null
            ? AssignmentProgressData::notStarted()
            : $progress->forSubmissions(new Collection([$submission]))[$submission->id]);
    }

    private function submissionOf(Request $request, Assignment $assignment): ?AssignmentSubmission
    {
        return AssignmentSubmission::query()
            ->where('assignment_id', $assignment->id)
            ->where('enrollment_id', $this->enrollmentOf($request, $assignment->classroom_id)->id)
            ->first();
    }

    private function enrollmentOf(Request $request, string $classroomId): ClassroomEnrollment
    {
        /** @var User $user */
        $user = $request->user();
        $enrollment = ClassroomEnrollment::activeOf($user, $classroomId);
        abort_if($enrollment === null, 403);

        return $enrollment;
    }
}
