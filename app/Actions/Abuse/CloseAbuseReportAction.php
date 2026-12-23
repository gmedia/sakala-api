<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportStatus;
use App\Exceptions\Abuse\AbuseReportClosedException;
use App\Models\AbuseReport;
use App\Models\User;
use App\Services\Abuse\AbuseReportJournal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closes an open report: something was done, nothing had to be done, or
 * another report covers it. Decided under the row lock, so of two admins the
 * second gets ABUSE_REPORT_CLOSED. Closing touches no project.
 */
final class CloseAbuseReportAction
{
    public function __construct(
        private readonly AbuseReportJournal $journal,
    ) {}

    /** @throws AbuseReportClosedException */
    public function resolve(User $admin, AbuseReport $report, string $resolution): AbuseReport
    {
        return $this->close($admin, $report, AbuseReportStatus::Actioned, AbuseReportEventType::Resolved, $resolution);
    }

    /** @throws AbuseReportClosedException */
    public function dismiss(User $admin, AbuseReport $report, string $note): AbuseReport
    {
        return $this->close($admin, $report, AbuseReportStatus::Dismissed, AbuseReportEventType::Dismissed, $note);
    }

    /**
     * @throws AbuseReportClosedException
     * @throws ValidationException when the other report is this one, gone, or a duplicate itself
     */
    public function duplicate(User $admin, AbuseReport $report, string $originalId, ?string $note): AbuseReport
    {
        return DB::transaction(function () use ($admin, $report, $originalId, $note): AbuseReport {
            // Both in ID order, so two reports marked as each other's duplicate cannot deadlock.
            $locked = AbuseReport::query()
                ->whereKey([$report->id, $originalId])
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'status'])
                ->keyBy('id');
            $original = $locked->get($originalId);

            if ($originalId === $report->id || $original === null || $original->status === AbuseReportStatus::Duplicate) {
                throw ValidationException::withMessages([
                    'duplicate_of' => ['Pilih laporan lain yang bukan duplikat.'],
                ]);
            }

            return $this->close($admin, $report, AbuseReportStatus::Duplicate, AbuseReportEventType::MarkedDuplicate, $note, $originalId);
        });
    }

    private function close(User $admin, AbuseReport $report, AbuseReportStatus $status, AbuseReportEventType $type, ?string $note, ?string $originalId = null): AbuseReport
    {
        return DB::transaction(function () use ($admin, $report, $status, $type, $note, $originalId): AbuseReport {
            $locked = $this->journal->lockOpen($report);
            $locked->status = $status;
            $locked->assigned_to ??= $admin->id;
            $locked->resolution = $note;
            $locked->resolved_by = $admin->id;
            $locked->resolved_at = now()->toImmutable();
            $locked->duplicate_of = $originalId;
            $locked->save();

            $this->journal->record($locked, $admin, $type, $note, $originalId === null ? [] : ['duplicate_of' => $originalId]);

            return $locked;
        });
    }
}
