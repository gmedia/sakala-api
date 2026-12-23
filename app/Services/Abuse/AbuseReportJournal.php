<?php

declare(strict_types=1);

namespace App\Services\Abuse;

use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportStatus;
use App\Exceptions\Abuse\AbuseReasonNamesReporterException;
use App\Exceptions\Abuse\AbuseReportClosedException;
use App\Exceptions\Abuse\AbuseReportMatchChangedException;
use App\Models\AbuseReport;
use App\Models\AbuseReportEvent;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * How a report changes: under its row lock, with a line in its timeline and
 * an audit event in the same transaction.
 *
 * Lock order: the report comes last, after users, workspaces, classrooms,
 * nodes, databases, buckets, Valkey stores, projects, and custom domains.
 * Suspending from a report holds the project first, so nothing may lock a
 * project, or write a new `project_id`, while it holds a report. Two reports
 * are locked in ID order.
 */
final class AbuseReportJournal
{
    /** Shorter names match ordinary words too often. */
    private const MIN_CHECKED_NAME_LENGTH = 3;

    public function __construct(
        private readonly SuspensionOrigins $origins,
    ) {}

    /**
     * The report, locked and still open. The caller is in a transaction.
     *
     * @throws AbuseReportClosedException
     */
    public function lockOpen(AbuseReport $report): AbuseReport
    {
        /** @var AbuseReport $locked */
        $locked = AbuseReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();

        if (! $locked->status->isOpen()) {
            throw new AbuseReportClosedException($locked->status);
        }

        return $locked;
    }

    /**
     * As lockOpen(), and still about the project the caller acts on: another
     * admin may have matched the report again since it was read.
     *
     * @throws AbuseReportClosedException
     * @throws AbuseReportMatchChangedException
     */
    public function lockOpenAbout(AbuseReport $report, string $projectId): AbuseReport
    {
        $locked = $this->lockOpen($report);

        if ($locked->project_id !== $projectId) {
            throw new AbuseReportMatchChangedException;
        }

        return $locked;
    }

    /** An admin who acts on a new report is working on it. */
    public function startTriage(AbuseReport $locked, User $admin): void
    {
        if ($locked->status === AbuseReportStatus::New) {
            $locked->status = AbuseReportStatus::Triaging;
        }

        $locked->assigned_to ??= $admin->id;
    }

    /** Back to `new`, with its assignee, so that `platform:health` tells maintainers again. */
    public function announceAgain(AbuseReport $locked): void
    {
        $locked->status = AbuseReportStatus::New;
    }

    /**
     * Refuses a text for the project's people that names a reporter:
     * the report's own, or for an appeal the one behind the suspension. A
     * safety net for a slip, not a proof: the admin still has to read it.
     *
     * @throws AbuseReasonNamesReporterException
     */
    public function assertDoesNotNameReporter(AbuseReport $report, string $text): void
    {
        foreach ($this->origins->behind($report) as $origin) {
            $email = trim((string) $origin->reporter_email);
            $name = trim((string) $origin->reporter_name);

            if (($email !== '' && Str::contains($text, $email, ignoreCase: true))
                || (mb_strlen($name) >= self::MIN_CHECKED_NAME_LENGTH && Str::contains($text, $name, ignoreCase: true))) {
                throw new AbuseReasonNamesReporterException;
            }
        }
    }

    /**
     * Metadata holds IDs, slugs, and codes. The note stays in the timeline and
     * out of the audit trail, because it may name the reporter.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function record(AbuseReport $report, ?User $admin, AbuseReportEventType $type, ?string $note = null, array $metadata = []): void
    {
        AbuseReportEvent::query()->create([
            'abuse_report_id' => $report->id,
            'type' => $type,
            'actor_id' => $admin?->id,
            'note' => $note,
            'metadata' => $metadata === [] ? null : $metadata,
        ]);

        // A public submission is not an account's doing; its row is the record.
        if ($admin === null) {
            return;
        }

        AuditEvent::query()->create([
            'actor_type' => User::class,
            'actor_id' => (string) $admin->id,
            'action' => $type->auditAction(),
            'subject_type' => AbuseReport::class,
            'subject_id' => $report->id,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'metadata' => ['reference' => $report->reference, 'category' => $report->category->value, 'status' => $report->status->value, ...$metadata],
        ]);
    }
}
