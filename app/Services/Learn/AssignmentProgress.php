<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Data\Learn\AssignmentParticipantRowData;
use App\Data\Learn\AssignmentProgressData;
use App\Data\Learn\AssignmentSummaryData;
use App\Enums\AssignmentCheckResult;
use App\Enums\AssignmentParticipantStatus;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\DeploymentFailureCategory;
use App\Enums\DeploymentStatus;
use App\Models\Assignment;
use App\Models\AssignmentCheck;
use App\Models\AssignmentSubmission;
use App\Models\ClassroomEnrollment;
use App\Models\Deployment;
use App\Services\Deployment\DeploymentFailureClassifier;
use App\Support\Learn\AssignmentCheckUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;

/**
 * Where participants stand on assignments, worked out when read (ADR-026,
 * design section 6), never stored:
 *
 * | Status        | Rule                                                                    |
 * | `not_started` | no project linked, or the linked project has no deployment              |
 * | `moved`       | the participant moved the linked project to their personal workspace    |
 * | `in_progress` | the latest deployment is queued, building, or starting                  |
 * | `failed`      | the latest deployment failed; category from DeploymentFailureClassifier |
 * | `unchecked`   | the latest deployment succeeded; no check of that deployment yet        |
 * | `unhealthy`   | the latest deployment succeeded; its latest check failed or unreachable |
 * | `healthy`     | the latest deployment succeeded; its latest check passed                |
 *
 * "Latest deployment" is the project's highest sequence that was not
 * cancelled. Whatever the number of submissions, this costs a fixed number
 * of queries: submissions, projects, their active deployments, submitted
 * deployments, latest deployments, the newest check of each submission, and
 * the newest check of each latest deployment, each in one query.
 */
final class AssignmentProgress
{
    /** Columns of a project the progress shows: never an environment value, a command, or an inspection result. */
    private const PROJECT_COLUMNS = ['id', 'workspace_id', 'name', 'slug', 'repository_url', 'branch', 'default_domain', 'status', 'runtime_status', 'active_deployment_id'];

    private const DEPLOYMENT_COLUMNS = ['id', 'project_id', 'sequence', 'status', 'commit_sha', 'failure_code', 'created_at', 'finished_at'];

    public function __construct(
        private readonly DeploymentFailureClassifier $classifier,
        private readonly AssignmentCheckUrl $checkUrls,
    ) {}

    /**
     * Progress of each submission, keyed by submission ID.
     *
     * @param  Collection<int, AssignmentSubmission>  $submissions
     * @return array<string, AssignmentProgressData>
     */
    public function forSubmissions(Collection $submissions): array
    {
        if ($submissions->isEmpty()) {
            return [];
        }

        $submissions->load([
            'project' => fn ($project) => $project->select(self::PROJECT_COLUMNS),
            'project.activeDeployment:id,commit_sha',
            'submittedDeployment:id,commit_sha',
            'assignment:id,check_path',
        ]);

        $projectIds = [];

        foreach ($submissions as $submission) {
            if ($submission->project !== null) {
                $projectIds[] = $submission->project->id;
            }
        }

        $latest = $this->latestDeployments($projectIds);
        $checks = $this->latestChecks($submissions->modelKeys());
        $checksOfLatest = $this->latestChecksOf(array_values(array_map(static fn (Deployment $deployment): string => $deployment->id, $latest)));

        $progress = [];

        foreach ($submissions as $submission) {
            $progress[$submission->id] = $this->progressOf($submission, $latest, $checks, $checksOfLatest);
        }

        return $progress;
    }

    /**
     * Every active participant of the assignment's class with their progress,
     * in the order they joined.
     *
     * @return list<AssignmentParticipantRowData>
     */
    public function participantsOf(Assignment $assignment): array
    {
        $enrollments = $this->participantsQuery($assignment)
            ->orderBy('joined_at')
            ->orderBy('id')
            ->get();

        return $this->rowsFor($assignment, $enrollments);
    }

    /**
     * One active participant of the assignment's class with their progress,
     * the same row participantsOf() gives; null when the enrollment is not an
     * active participant of that class.
     */
    public function participantOf(Assignment $assignment, string $enrollmentId): ?AssignmentParticipantRowData
    {
        $enrollments = $this->participantsQuery($assignment)->whereKey($enrollmentId)->get();

        return $this->rowsFor($assignment, $enrollments)[0] ?? null;
    }

    /**
     * Active participants of the assignment's class, with the account fields
     * their row shows.
     *
     * @return Builder<ClassroomEnrollment>
     */
    private function participantsQuery(Assignment $assignment): Builder
    {
        return ClassroomEnrollment::query()
            ->where('classroom_id', $assignment->classroom_id)
            ->where('status', ClassroomEnrollmentStatus::Active)
            ->with('user:id,name,username');
    }

    /**
     * @param  Collection<int, ClassroomEnrollment>  $enrollments
     * @return list<AssignmentParticipantRowData>
     */
    private function rowsFor(Assignment $assignment, Collection $enrollments): array
    {
        $submissions = AssignmentSubmission::query()
            ->where('assignment_id', $assignment->id)
            ->whereIn('enrollment_id', $enrollments->modelKeys())
            ->get();
        $progress = $this->forSubmissions($submissions);
        $byEnrollment = $submissions->keyBy('enrollment_id');

        $rows = [];

        foreach ($enrollments as $enrollment) {
            $submission = $byEnrollment->get($enrollment->id);
            $rows[] = new AssignmentParticipantRowData(
                $enrollment,
                $submission === null ? AssignmentProgressData::notStarted() : $progress[$submission->id],
            );
        }

        return $rows;
    }

    /** @param list<AssignmentParticipantRowData> $rows */
    public function summarize(Assignment $assignment, array $rows): AssignmentSummaryData
    {
        $counts = array_fill_keys(array_column(AssignmentParticipantStatus::cases(), 'value'), 0);
        $categories = array_fill_keys(array_column(DeploymentFailureCategory::cases(), 'value'), 0);
        $submitted = 0;
        $late = 0;

        foreach ($rows as $row) {
            $progress = $row->progress;
            $counts[$progress->status->value]++;

            if ($progress->failureCategory !== null) {
                $categories[$progress->failureCategory->value]++;
            }

            if ($progress->submitted()) {
                $submitted++;
                $late += $progress->submission?->late === true ? 1 : 0;
            }
        }

        // Most frequent first; ties in the enum's order. Categories nobody hit are left out.
        $failureCategories = [];

        foreach (DeploymentFailureCategory::cases() as $category) {
            if ($categories[$category->value] > 0) {
                $failureCategories[] = ['category' => $category, 'count' => $categories[$category->value]];
            }
        }

        usort($failureCategories, fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return new AssignmentSummaryData($assignment->id, count($rows), $counts, $failureCategories, $submitted, $late);
    }

    /** The derived status of one latest deployment and the latest check (see the class comment). */
    public static function statusOf(?Deployment $latest, ?AssignmentCheck $lastCheck): AssignmentParticipantStatus
    {
        return match (true) {
            $latest === null => AssignmentParticipantStatus::NotStarted,
            $latest->status->isActive() => AssignmentParticipantStatus::InProgress,
            $latest->status === DeploymentStatus::Succeeded => match (true) {
                $lastCheck === null || $lastCheck->deployment_id !== $latest->id => AssignmentParticipantStatus::Unchecked,
                $lastCheck->result === AssignmentCheckResult::Passed => AssignmentParticipantStatus::Healthy,
                default => AssignmentParticipantStatus::Unhealthy,
            },
            default => AssignmentParticipantStatus::Failed,
        };
    }

    /**
     * @param  array<string, Deployment>  $latest  by project ID
     * @param  array<string, AssignmentCheck>  $checks  newest check by submission ID, of any deployment
     * @param  array<string, array<string, AssignmentCheck>>  $checksOfLatest  newest check by submission ID, then deployment ID
     */
    private function progressOf(AssignmentSubmission $submission, array $latest, array $checks, array $checksOfLatest): AssignmentProgressData
    {
        $project = $submission->project;

        if ($project === null) {
            // The link was released by a move, not by a deletion (slice A5).
            return $submission->project_id === null && $submission->project_moved_at !== null
                ? AssignmentProgressData::moved($submission)
                : AssignmentProgressData::notStarted($submission);
        }

        $deployment = $latest[$project->id] ?? null;
        $check = $checks[$submission->id] ?? null;
        // The status reads the newest check OF the latest deployment, not the
        // newest row: a slow check of an older deployment recorded later must
        // not hide the latest one's (review of PR #234).
        $status = self::statusOf($deployment, $deployment === null ? null : ($checksOfLatest[$submission->id][$deployment->id] ?? null));

        return new AssignmentProgressData(
            status: $status,
            failureCategory: $status === AssignmentParticipantStatus::Failed && $deployment !== null
                ? ($deployment->failure_code === null ? DeploymentFailureCategory::Unknown : $this->classifier->classify($deployment->failure_code)->category)
                : null,
            submission: $submission,
            project: $project,
            checkUrl: $this->checkUrlOf($submission),
            latestDeployment: $deployment,
            lastCheck: $check,
        );
    }

    private function checkUrlOf(AssignmentSubmission $submission): ?string
    {
        $project = $submission->project;
        $path = $submission->assignment?->check_path;

        if ($project === null || $path === null) {
            return null;
        }

        try {
            return $this->checkUrls->for($project, $path);
        } catch (LogicException) {
            return null;
        }
    }

    /**
     * The latest deployment that was not cancelled, per project, in one query.
     *
     * @param  list<string>  $projectIds
     * @return array<string, Deployment>
     */
    private function latestDeployments(array $projectIds): array
    {
        if ($projectIds === []) {
            return [];
        }

        $cancelled = DeploymentStatus::Cancelled->value;

        return Deployment::query()
            ->select(self::DEPLOYMENT_COLUMNS)
            ->whereIn('project_id', $projectIds)
            ->where('status', '!=', $cancelled)
            ->where('sequence', fn (QueryBuilder $newest) => $newest
                ->from('deployments', 'newest')
                ->selectRaw('MAX(newest.sequence)')
                ->whereColumn('newest.project_id', 'deployments.project_id')
                ->where('newest.status', '!=', $cancelled))
            ->get()
            ->keyBy('project_id')
            ->all();
    }

    /**
     * The newest check per submission, in one query.
     *
     * @param  array<int, string>  $submissionIds
     * @return array<string, AssignmentCheck>
     */
    private function latestChecks(array $submissionIds): array
    {
        return AssignmentCheck::query()
            ->whereIn('submission_id', $submissionIds)
            ->where('id', fn (QueryBuilder $newest) => $newest
                ->from('assignment_checks', 'newest')
                ->selectRaw('MAX(newest.id)')
                ->whereColumn('newest.submission_id', 'assignment_checks.submission_id'))
            ->get()
            ->keyBy('submission_id')
            ->all();
    }

    /**
     * The newest check of each submission for each of the given deployments,
     * in one query. A submission sees its own project's deployments, plus a
     * project it linked before, so the caller picks the one of its latest
     * deployment.
     *
     * @param  list<string>  $deploymentIds
     * @return array<string, array<string, AssignmentCheck>> submission ID => deployment ID => check
     */
    private function latestChecksOf(array $deploymentIds): array
    {
        if ($deploymentIds === []) {
            return [];
        }

        $checks = [];

        AssignmentCheck::query()
            ->whereIn('deployment_id', $deploymentIds)
            ->where('id', fn (QueryBuilder $newest) => $newest
                ->from('assignment_checks', 'newest')
                ->selectRaw('MAX(newest.id)')
                ->whereColumn('newest.submission_id', 'assignment_checks.submission_id')
                ->whereColumn('newest.deployment_id', 'assignment_checks.deployment_id'))
            ->get()
            ->each(function (AssignmentCheck $check) use (&$checks): void {
                $checks[$check->submission_id][(string) $check->deployment_id] = $check;
            });

        return $checks;
    }
}
