<?php

declare(strict_types=1);

namespace App\Services\Abuse;

use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportSource;
use App\Enums\AppealDecision;
use App\Models\AbuseReport;
use App\Models\AbuseReportEvent;
use App\Models\ProjectControlRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * What appeals and suspensions know of each other. An appeal is open only
 * while its suspension stands: lifting the suspension and deleting the
 * project close it in the same transaction, under the project row lock.
 */
final class SuspensionAppeals
{
    public function __construct(
        private readonly AbuseReportJournal $journal,
    ) {}

    /** Closes the open appeal of a project whose suspension just ended. The caller holds the project row lock. */
    public function closeOpenOf(string $projectId, AppealDecision $decision, ?User $admin = null): void
    {
        $open = AbuseReport::query()
            ->where('project_id', $projectId)
            ->where('source', AbuseReportSource::Appeal)
            ->open()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($open as $appeal) {
            $this->close($appeal, $decision, $admin, null);
        }
    }

    /** The appeal is locked and open. $message is what the project's people read. */
    public function close(AbuseReport $locked, AppealDecision $decision, ?User $admin, ?string $message): void
    {
        $locked->status = $decision->reportStatus();
        $locked->appeal_decision = $decision;
        $locked->resolution = $message;
        $locked->assigned_to ??= $admin?->id;
        $locked->resolved_by = $admin?->id;
        $locked->resolved_at = now()->toImmutable();
        $locked->save();

        $this->journal->record($locked, $admin, $decision->eventType(), $message, $admin === null ? [] : [
            'project_id' => $locked->project_id,
            'project_control_request_id' => $locked->project_control_request_id,
            'decider_suspended' => self::suspendedBy($locked->suspension, $admin),
        ]);
    }

    /** Whether this admin made the suspension. Another maintainer should decide the appeal when there is one. */
    public static function suspendedBy(?ProjectControlRequest $suspension, User $admin): bool
    {
        return $suspension !== null
            && $suspension->actor_type === User::class
            && (string) $suspension->actor_id === (string) $admin->id;
    }

    /**
     * The reports a suspension was made from: the one about the project, or
     * the one behind "suspend all projects of this owner".
     *
     * @return Collection<int, AbuseReport>
     */
    public function reportsBehind(int $suspensionId): Collection
    {
        return AbuseReport::query()
            ->whereIn('id', AbuseReportEvent::query()
                ->select('abuse_report_id')
                ->where('type', AbuseReportEventType::ProjectSuspended)
                ->where('metadata->project_control_request_id', $suspensionId))
            ->orderBy('id')
            ->get();
    }
}
