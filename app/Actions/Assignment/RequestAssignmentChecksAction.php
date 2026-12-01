<?php

declare(strict_types=1);

namespace App\Actions\Assignment;

use App\Data\Learn\AssignmentCheckRequestData;
use App\Enums\AssignmentCheckOutcome;
use App\Enums\AssignmentCheckSkipReason;
use App\Enums\AssignmentCheckTrigger;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Exceptions\Classroom\AssignmentCheckRateLimitedException;
use App\Jobs\Learn\RunAssignmentCheckJob;
use App\Models\Assignment;
use App\Models\AssignmentSubmission;
use App\Models\ClassroomEnrollment;
use App\Models\Project;
use App\Models\User;
use App\Services\Learn\AssignmentRules;
use App\Support\Learn\AssignmentAudit;
use Illuminate\Support\Facades\RateLimiter;

/**
 * "Periksa ulang" (ADR-026, design section 6): staff ask to check one
 * participant again, or every participant of the assignment. Only projects
 * that are running get a request; a sleeping project is skipped with
 * `sleeping` and anything else not running with `not_running`, so a check
 * never wakes one. Each request runs in RunAssignmentCheckJob, so a class of
 * slow applications never holds the HTTP request open.
 *
 * Limited per project (`rate_limits.assignment_recheck` per minute) and,
 * for a round, per class (`rate_limits.assignment_recheck_round` per 10
 * minutes), with keys in the cache like every RateLimiter limit. A single
 * check past its project's limit is refused; a round skips such a project
 * with `rate_limited`, so a round cannot reach a project more often than a
 * single check could.
 */
final class RequestAssignmentChecksAction
{
    private const PROJECT_KEY = 'assignment-recheck:project:';

    private const ROUND_KEY = 'assignment-recheck:classroom:';

    /**
     * @return list<AssignmentCheckRequestData>
     *
     * @throws AssignmentCheckRateLimitedException
     */
    public function handle(User $actor, Assignment $assignment, ?ClassroomEnrollment $only): array
    {
        if ($only === null) {
            $this->throttle(self::ROUND_KEY.$assignment->classroom_id, AssignmentRules::recheckRoundsPerClassroom(), AssignmentRules::RECHECK_ROUND_WINDOW_SECONDS);
        }

        $enrollments = $only !== null
            ? collect([$only])
            : ClassroomEnrollment::query()
                ->where('classroom_id', $assignment->classroom_id)
                ->where('status', ClassroomEnrollmentStatus::Active)
                ->orderBy('joined_at')
                ->orderBy('id')
                ->get(['id']);

        $submissions = AssignmentSubmission::query()
            ->where('assignment_id', $assignment->id)
            ->whereIn('enrollment_id', $enrollments->pluck('id'))
            ->with(['project:id,status,runtime_status,active_deployment_id'])
            ->get()
            ->keyBy('enrollment_id');

        $results = [];

        foreach ($enrollments as $enrollment) {
            $submission = $submissions->get($enrollment->id);
            $results[] = $this->request($submission, $enrollment->id, $only !== null);
        }

        AssignmentAudit::record($actor, 'assignment.checks_requested', $assignment, [
            'enrollment_id' => $only?->id,
            'queued' => count(array_filter($results, fn (AssignmentCheckRequestData $result): bool => $result->outcome === AssignmentCheckOutcome::Queued)),
        ]);

        return $results;
    }

    private function request(?AssignmentSubmission $submission, string $enrollmentId, bool $single): AssignmentCheckRequestData
    {
        $project = $submission?->project;
        $reason = $this->skipReason($project);

        if ($submission === null || $project === null || $reason !== null) {
            return new AssignmentCheckRequestData($enrollmentId, $submission?->id, AssignmentCheckOutcome::Skipped, $reason ?? AssignmentCheckSkipReason::NoProject);
        }

        $withinLimit = $this->hit(self::PROJECT_KEY.$project->id, AssignmentRules::recheckPerProject(), AssignmentRules::RECHECK_PROJECT_WINDOW_SECONDS);

        if (! $withinLimit && $single) {
            throw new AssignmentCheckRateLimitedException(max(1, RateLimiter::availableIn(self::PROJECT_KEY.$project->id)));
        }

        if (! $withinLimit) {
            return new AssignmentCheckRequestData($enrollmentId, $submission->id, AssignmentCheckOutcome::Skipped, AssignmentCheckSkipReason::RateLimited);
        }

        RunAssignmentCheckJob::dispatch($submission->id, (string) $project->active_deployment_id, AssignmentCheckTrigger::Manual);

        return new AssignmentCheckRequestData($enrollmentId, $submission->id, AssignmentCheckOutcome::Queued);
    }

    private function skipReason(?Project $project): ?AssignmentCheckSkipReason
    {
        return match (true) {
            $project === null => AssignmentCheckSkipReason::NoProject,
            $project->runtime_status === RuntimeStatus::Sleeping => AssignmentCheckSkipReason::Sleeping,
            $project->runtime_status !== RuntimeStatus::Running,
            $project->status !== ProjectStatus::Active,
            $project->active_deployment_id === null => AssignmentCheckSkipReason::NotRunning,
            default => null,
        };
    }

    /** @throws AssignmentCheckRateLimitedException */
    private function throttle(string $key, int $maxAttempts, int $decaySeconds): void
    {
        if (! $this->hit($key, $maxAttempts, $decaySeconds)) {
            throw new AssignmentCheckRateLimitedException(max(1, RateLimiter::availableIn($key)));
        }
    }

    /**
     * Counts one attempt and says whether it is within the limit. One atomic
     * cache increment (RateLimiter::hit() returns the new count), so two
     * requests at once cannot both see the last free attempt, as a check
     * followed by a hit could (review of PR #234). Attempts past the limit
     * still count, inside the same window.
     */
    private function hit(string $key, int $maxAttempts, int $decaySeconds): bool
    {
        return RateLimiter::hit($key, $decaySeconds) <= $maxAttempts;
    }
}
