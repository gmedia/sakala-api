<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Data\Abuse\TriageAbuseReportData;
use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportSource;
use App\Exceptions\Abuse\AbuseReportClosedException;
use App\Models\AbuseReport;
use App\Models\Project;
use App\Models\User;
use App\Services\Abuse\AbuseReportJournal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An admin takes an open report, and corrects its category, severity, or
 * project. Also how an admin takes one over from another: the last one to
 * triage is the assignee.
 */
final class TriageAbuseReportAction
{
    public function __construct(
        private readonly AbuseReportJournal $journal,
    ) {}

    /**
     * @throws AbuseReportClosedException
     * @throws ValidationException
     */
    public function handle(User $admin, AbuseReport $report, TriageAbuseReportData $data): AbuseReport
    {
        // A detector's finding is about the project it measured, and both are its dedupe key; an appeal is about its suspension.
        if (($report->source->isDetector() || $report->source === AbuseReportSource::Appeal) && ($data->projectId !== null || $data->category !== null)) {
            throw ValidationException::withMessages([
                $data->projectId !== null ? 'project_id' : 'category' => ['Kategori dan proyek dari temuan otomatis atau banding tidak bisa diubah.'],
            ]);
        }

        return DB::transaction(function () use ($admin, $report, $data): AbuseReport {
            // Before the report (AbuseReportJournal), because writing project_id locks its row.
            $project = $data->projectId === null ? null : Project::query()->whereKey($data->projectId)->sharedLock()->first(['id', 'workspace_id']);

            if ($data->projectId !== null && $project === null) {
                throw ValidationException::withMessages(['project_id' => ['Proyek ini tidak ada atau sudah dihapus.']]);
            }

            $locked = $this->journal->lockOpen($report);
            $this->journal->startTriage($locked, $admin);
            $locked->assigned_to = $admin->id;
            $locked->category = $data->category ?? $locked->category;
            $locked->severity = $data->severity ?? $locked->severity;

            if ($project !== null && $project->id !== $locked->project_id) {
                $locked->project_id = $project->id;
                $locked->workspace_id = $project->workspace_id;
                // It was about the project matched before.
                $locked->project_control_request_id = null;
            }

            $locked->save();

            $this->journal->record($locked, $admin, AbuseReportEventType::Triaged, $data->note, [
                'severity' => $locked->severity?->value,
                'project_id' => $locked->project_id,
            ]);

            return $locked;
        });
    }
}
