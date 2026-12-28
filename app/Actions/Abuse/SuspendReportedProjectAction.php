<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Actions\Admin\SuspendProjectAction;
use App\Data\Admin\ProjectControlData;
use App\Enums\AbuseReportEventType;
use App\Exceptions\Abuse\AbuseReasonNamesReporterException;
use App\Exceptions\Abuse\AbuseReportClosedException;
use App\Exceptions\Abuse\AbuseReportMatchChangedException;
use App\Exceptions\Abuse\AbuseReportNotMatchedException;
use App\Models\AbuseReport;
use App\Models\Project;
use App\Models\ProjectControlRequest;
use App\Models\User;
use App\Services\Abuse\AbuseReportJournal;

/**
 * Suspends the project a report is about, exactly as the admin project page
 * does, and writes it in the report in the same transaction.
 */
final class SuspendReportedProjectAction
{
    public function __construct(
        private readonly SuspendProjectAction $suspend,
        private readonly AbuseReportJournal $journal,
    ) {}

    /**
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotMatchedException
     * @throws AbuseReportMatchChangedException
     * @throws AbuseReasonNamesReporterException
     */
    public function handle(User $admin, AbuseReport $report, string $projectId, ProjectControlData $data): AbuseReport
    {
        $project = $report->project ?? throw new AbuseReportNotMatchedException;

        // The project the admin saw, for whom the reason was written.
        if ($project->id !== $projectId) {
            throw new AbuseReportMatchChangedException;
        }

        $this->suspendFrom($admin, $report, $projectId, $project, $data);

        return $report->refresh();
    }

    /**
     * Also for the owner's other projects; $reportedProjectId is the one the
     * report must still be about. A retry with the same
     * `Idempotency-Key` is answered by the suspension itself and records
     * nothing twice, also once the report is closed.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function suspendFrom(User $admin, AbuseReport $report, string $reportedProjectId, Project $project, ProjectControlData $data, array $metadata = []): void
    {
        $this->suspend->handle($project, $admin, $data, function (ProjectControlRequest $request) use ($admin, $report, $reportedProjectId, $project, $data, $metadata): void {
            $locked = $this->journal->lockOpenAbout($report, $reportedProjectId);
            $this->journal->assertDoesNotNameReporter($locked, $data->reason);
            $this->journal->startTriage($locked, $admin);

            if ($locked->project_id === $project->id) {
                $locked->project_control_request_id = $request->id;
            }

            $locked->save();

            $this->journal->record($locked, $admin, AbuseReportEventType::ProjectSuspended, $data->reason, [
                'project_id' => $project->id,
                'project_slug' => $project->slug,
                'project_control_request_id' => $request->id,
                ...$metadata,
            ]);
        });
    }
}
