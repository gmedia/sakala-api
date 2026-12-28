<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Data\Abuse\OwnerSuspensionData;
use App\Data\Admin\ProjectControlData;
use App\Enums\OwnerSuspensionOutcome;
use App\Enums\ProjectStatus;
use App\Exceptions\Abuse\AbuseReasonNamesReporterException;
use App\Exceptions\Abuse\AbuseReportClosedException;
use App\Exceptions\Abuse\AbuseReportMatchChangedException;
use App\Exceptions\Abuse\AbuseReportNotMatchedException;
use App\Models\AbuseReport;
use App\Models\Project;
use App\Models\User;
use App\Services\Abuse\AbuseReportJournal;
use App\Services\Abuse\OwnedProjects;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Suspends every project in the workspaces an owner of the reported project
 * owns (OwnedProjects); accounts themselves cannot be suspended. One
 * transaction per project, so one that cannot be suspended now does not undo
 * the others, and sending the request again only takes on what is left.
 */
final class SuspendOwnerProjectsAction
{
    public function __construct(
        private readonly SuspendReportedProjectAction $suspend,
        private readonly OwnedProjects $ownedProjects,
        private readonly AbuseReportJournal $journal,
    ) {}

    /**
     * @return list<OwnerSuspensionData>
     *
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotMatchedException
     * @throws AbuseReasonNamesReporterException
     * @throws ValidationException when the account does not own the project's workspace
     */
    public function handle(User $admin, AbuseReport $report, int $ownerId, ProjectControlData $data): array
    {
        $project = $report->project ?? throw new AbuseReportNotMatchedException;
        $owner = $project->loadMissing('workspace')->workspace?->owners()->firstWhere('id', $ownerId);

        if ($owner === null) {
            throw ValidationException::withMessages(['user_id' => ['Akun ini bukan pemilik workspace proyek yang dilaporkan.']]);
        }

        // Each project checks both again under the row locks; this answers before the first one.
        if (! $report->status->isOpen()) {
            throw new AbuseReportClosedException($report->status);
        }

        $this->journal->assertDoesNotNameReporter($report, $data->reason);

        $results = [];

        foreach ($this->ownedProjects->of($owner) as $owned) {
            $results[] = $this->suspendOne($admin, $report, $project->id, $owner, $owned, $data);
        }

        return $results;
    }

    private function suspendOne(User $admin, AbuseReport $report, string $reportedProjectId, User $owner, Project $project, ProjectControlData $data): OwnerSuspensionData
    {
        if ($project->status === ProjectStatus::Suspended) {
            return new OwnerSuspensionData($project, OwnerSuspensionOutcome::AlreadySuspended);
        }

        // One key per project, always the same for the same request.
        $key = $data->idempotencyKey === null ? null : Uuid::uuid5($project->id, $data->idempotencyKey)->toString();

        try {
            $this->suspend->suspendFrom($admin, $report, $reportedProjectId, $project, new ProjectControlData($data->reason, $key), ['owner_id' => $owner->id]);
        } catch (HttpExceptionInterface|ModelNotFoundException|AbuseReportClosedException|AbuseReportMatchChangedException) {
            // Suspended by someone else, busy, or deleted since the list was read, or the
            // report was closed or matched again: the admin still gets what was done before.
            return new OwnerSuspensionData($project, $project->fresh()?->status === ProjectStatus::Suspended
                ? OwnerSuspensionOutcome::AlreadySuspended
                : OwnerSuspensionOutcome::Failed);
        }

        return new OwnerSuspensionData($project->refresh(), OwnerSuspensionOutcome::Suspended);
    }
}
