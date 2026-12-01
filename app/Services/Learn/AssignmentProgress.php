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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;

/**
 * Where participants stand on assignments, worked out when read (ADR-026,
 * design section 6), never stored:
 *
 * | Status        | Rule                                                                    |
 * | `not_started` | no project linked, or the linked project has no deployment              |
 * | `in_progress` | the latest deployment is queued, building, or starting                  |
 * | `failed`      | the latest deployment failed; category from DeploymentFailureClassifier |
 * | `unchecked`   | the latest deployment succeeded; no check of that deployment yet        |
 * | `unhealthy`   | the latest deployment succeeded; its latest check failed or unreachable |
 * | `healthy`     | the latest deployment succeeded; its latest check passed                |
 *
 * "Latest deployment" is the project's highest sequence that was not
 * cancelled. Whatever the number of submissions, this costs a fixed number
 * of queries: submissions, projects, their active deployments, submitted
 * deployments, latest deployments, and latest checks, each in one query.
 */
final class AssignmentProgress
{
    /** Columns of a project the progress shows. */
    private const PROJECT_COLUMNS = ['id', 'workspace_id', 'name', 'slug', 'default_domain', 'status', 'runtime_status', 'active_deployment_id'];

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

        $progress = [];

        foreach ($submissions as $submission) {
            $progress[$submission->id] = $this->progressOf($submission, $latest, $checks);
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
        $enrollments = ClassroomEnrollment::query()
            ->where('classroom_id', $assignment->classroom_id)
            ->where('status', ClassroomEnrollmentStatus::Active)
            ->with('user:id,name,username')
            ->orderBy('joined_at')
            ->orderBy('id')
            ->get();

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
     * @param  array<string, AssignmentCheck>  $checks  by submission ID
     */
    private function progressOf(AssignmentSubmission $submission, array $latest, array $checks): AssignmentProgressData
    {
        $project = $submission->project;

        if ($project === null) {
            return AssignmentProgressData::notStarted($submission);
        }

        $deployment = $latest[$project->id] ?? null;
        $check = $checks[$submission->id] ?? null;
        $status = self::statusOf($deployment, $check);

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
}
