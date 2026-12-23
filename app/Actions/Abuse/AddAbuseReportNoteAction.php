<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Enums\AbuseReportEventType;
use App\Models\AbuseReport;
use App\Models\User;
use App\Services\Abuse\AbuseReportJournal;
use Illuminate\Support\Facades\DB;

/** A note in the timeline, for admins only. Also on a closed report, because an answer can come later. */
final class AddAbuseReportNoteAction
{
    public function __construct(
        private readonly AbuseReportJournal $journal,
    ) {}

    public function handle(User $admin, AbuseReport $report, string $note): AbuseReport
    {
        return DB::transaction(function () use ($admin, $report, $note): AbuseReport {
            $this->journal->record($report, $admin, AbuseReportEventType::NoteAdded, $note);

            return $report;
        });
    }
}
