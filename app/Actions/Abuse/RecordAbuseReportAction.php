<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Data\Abuse\RecordedAbuseReportData;
use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportStatus;
use App\Models\AbuseReport;
use App\Models\Project;
use App\Models\User;
use App\Services\Abuse\AbuseReportJournal;
use App\Services\Abuse\ReportedProjectFinder;
use App\Support\Abuse\AbuseReference;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * An admin types in a report that came by email, or something they found. The
 * reporter gets no automatic email: the admin answers in the mailbox.
 */
final class RecordAbuseReportAction
{
    public function __construct(
        private readonly ReportedProjectFinder $projects,
        private readonly AbuseReportJournal $journal,
    ) {}

    public function handle(User $admin, RecordedAbuseReportData $data): AbuseReport
    {
        // Per admin, so a key can never return a report another admin typed in.
        $submissionKey = $data->idempotencyKey === null ? null : hash('sha256', "admin:{$admin->id}:{$data->idempotencyKey}");

        return $this->keptWith($submissionKey) ?? $this->store($admin, $data, $submissionKey);
    }

    private function keptWith(?string $submissionKey): ?AbuseReport
    {
        return $submissionKey === null ? null : AbuseReport::query()->where('submission_key', $submissionKey)->first();
    }

    private function store(User $admin, RecordedAbuseReportData $data, ?string $submissionKey): AbuseReport
    {
        $project = match (true) {
            $data->projectId !== null => Project::query()->find($data->projectId, ['id', 'workspace_id']),
            $data->target !== null => $this->projects->find($data->target->host),
            default => null,
        };

        try {
            return DB::transaction(function () use ($admin, $data, $submissionKey, $project): AbuseReport {
                $now = now();
                $report = AbuseReport::query()->create([
                    'reference' => AbuseReference::generate(),
                    'source' => $data->source,
                    'category' => $data->category,
                    'status' => AbuseReportStatus::New,
                    'severity' => $data->severity,
                    'target_url' => $data->target?->url,
                    'target_host' => $data->target?->host,
                    'project_id' => $project?->id,
                    'workspace_id' => $project?->workspace_id,
                    'reporter_email' => $data->reporterEmail,
                    'reporter_name' => $data->reporterName,
                    'description' => $data->description,
                    'first_seen_at' => $now,
                    'last_seen_at' => $now,
                    'submission_key' => $submissionKey,
                ]);

                $this->journal->record($report, $admin, AbuseReportEventType::Recorded, metadata: [
                    'source' => $data->source->value,
                    'project_id' => $project?->id,
                ]);

                return $report;
            });
        } catch (UniqueConstraintViolationException $exception) {
            return $this->keptWith($submissionKey) ?? throw $exception;
        }
    }
}
