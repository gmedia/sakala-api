<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Actions\Admin\UnsuspendProjectAction;
use App\Data\Admin\ProjectControlData;
use App\Enums\AbuseReportSource;
use App\Enums\AppealDecision;
use App\Enums\NotificationCategory;
use App\Exceptions\Abuse\AbuseReasonNamesReporterException;
use App\Exceptions\Abuse\AbuseReportClosedException;
use App\Exceptions\Abuse\AbuseReportNotAppealException;
use App\Exceptions\Abuse\AbuseReportNotMatchedException;
use App\Models\AbuseReport;
use App\Models\Project;
use App\Models\ProjectControlRequest;
use App\Models\User;
use App\Notifications\Abuse\SuspensionAppealDecidedNotification;
use App\Services\Abuse\AbuseReportJournal;
use App\Services\Abuse\SuspensionAppeals;
use App\Services\Notification\UserNotifier;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An admin decides an appeal: lift the suspension, or uphold it. The
 * project's people read `message` as the admin wrote it, in the Console and
 * by email, whatever their notification preferences say. The admin who
 * suspended may decide too, because there may be no other; the audit event
 * says so (`decider_suspended`).
 */
final class DecideSuspensionAppealAction
{
    public function __construct(
        private readonly UnsuspendProjectAction $unsuspend,
        private readonly SuspensionAppeals $appeals,
        private readonly AbuseReportJournal $journal,
        private readonly UserNotifier $notifier,
    ) {}

    /**
     * Lifts the suspension exactly as the admin project page does, and closes
     * the appeal in the same transaction. A retry with the same key is
     * answered by the unsuspension itself.
     *
     * @throws AbuseReasonNamesReporterException
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotAppealException
     * @throws AbuseReportNotMatchedException
     */
    public function lift(User $admin, AbuseReport $appeal, ProjectControlData $data): AbuseReport
    {
        $this->assertAppeal($appeal);

        if (! $appeal->status->isOpen() && ! $this->isRetry($data)) {
            throw new AbuseReportClosedException($appeal->status);
        }

        $project = $appeal->project ?? throw new AbuseReportNotMatchedException;

        $this->unsuspend->handle($project, $admin, $data, function () use ($admin, $appeal, $project, $data): void {
            $this->close($admin, $appeal, $project, AppealDecision::Lifted, $data->reason);
        });

        return $appeal->refresh();
    }

    /**
     * @throws AbuseReasonNamesReporterException
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotAppealException
     */
    public function uphold(User $admin, AbuseReport $appeal, string $message): AbuseReport
    {
        $this->assertAppeal($appeal);

        return DB::transaction(function () use ($admin, $appeal, $message): AbuseReport {
            // The project first: lifting its suspension at the same moment closes the appeal under this lock.
            $project = Project::query()->whereKey($appeal->project_id)->sharedLock()->first();

            return $this->close($admin, $appeal, $project, AppealDecision::Upheld, $message);
        });
    }

    private function close(User $admin, AbuseReport $appeal, ?Project $project, AppealDecision $decision, string $message): AbuseReport
    {
        $locked = $this->journal->lockOpen($appeal);

        if ($locked->project_control_request_id !== null) {
            foreach ($this->appeals->reportsBehind($locked->project_control_request_id) as $report) {
                $this->journal->assertDoesNotNameReporter($report, $message);
            }
        }

        $this->appeals->close($locked, $decision, $admin, $message);

        if ($project !== null) {
            $this->tell($project, $decision, $message);
        }

        return $locked;
    }

    private function assertAppeal(AbuseReport $appeal): void
    {
        if ($appeal->source !== AbuseReportSource::Appeal) {
            throw new AbuseReportNotAppealException;
        }
    }

    private function isRetry(ProjectControlData $data): bool
    {
        return $data->idempotencyKey !== null
            && ProjectControlRequest::query()->where('idempotency_key', $data->idempotencyKey)->exists();
    }

    private function tell(Project $project, AppealDecision $decision, string $message): void
    {
        $lifted = $decision === AppealDecision::Lifted;

        $this->notifier->sendToProject(
            $project,
            NotificationCategory::ProjectIssue,
            $lifted ? 'Banding diterima' : 'Banding ditolak',
            $lifted
                ? "Penangguhan {$project->name} dibuka setelah admin Sakala meninjau banding. Pesan dari admin: {$message}"
                : "{$project->name} tetap ditangguhkan setelah admin Sakala meninjau banding. Pesan dari admin: {$message}",
            mandatory: true,
        );

        if (! config('sakala.email_delivery_enabled')) {
            return;
        }

        DB::afterCommit(function () use ($project, $lifted, $message): void {
            try {
                $recipients = $this->notifier->projectRecipients($project);
            } catch (Throwable $exception) {
                report($exception);

                return;
            }

            foreach ($recipients as $recipient) {
                try {
                    $recipient->notify(new SuspensionAppealDecidedNotification($project->id, $project->name, $lifted, $message));
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }
}
