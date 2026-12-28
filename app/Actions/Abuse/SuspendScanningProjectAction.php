<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Actions\Admin\SuspendProjectAction;
use App\Data\Admin\ProjectControlData;
use App\Enums\AbuseReportEventType;
use App\Enums\ProjectControlAction;
use App\Exceptions\Abuse\AbuseReportRuleException;
use App\Exceptions\Abuse\AutomaticSuspensionHeldException;
use App\Models\AbuseReport;
use App\Models\Project;
use App\Models\ProjectControlRequest;
use App\Services\Abuse\AbuseReportJournal;
use App\Services\Abuse\DetectorRules;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Suspends a project that scans other systems, without waiting for an admin
 * (`SAKALA_ABUSE_AUTO_SUSPEND_EGRESS`). It goes through the admins' suspension
 * and gives way to them: a project somebody suspends at the same moment is
 * suspended once, and one whose suspension an admin lifted, whoever made it, is
 * left to people for DetectorRules::DECISION_HOLDS_DAYS. That covers any
 * minute measured before the lift as well.
 *
 * The report goes back to `new` if an admin already took it, so maintainers are
 * told to look at it.
 */
final class SuspendScanningProjectAction
{
    /** Read by the project's people. It says what was measured and accuses nobody. */
    public const REASON = 'Proyek ini terus membuka koneksi ke ratusan alamat atau port berbeda setiap menit, pola yang biasanya berasal dari pemindaian ke sistem lain. Penangguhan ini otomatis. Kalau ini keliru, ajukan banding dari halaman proyek ini di Console dan admin akan memeriksanya.';

    public function __construct(
        private readonly SuspendProjectAction $suspend,
        private readonly AbuseReportJournal $journal,
    ) {}

    /** @return bool Whether this call suspended the project. */
    public function handle(AbuseReport $report, Project $project): bool
    {
        if (! DetectorRules::egressSuspends() || $this->isHeld($project)) {
            return false;
        }

        try {
            $this->suspend->handle($project, null, new ProjectControlData(self::REASON, null), function (ProjectControlRequest $request) use ($report, $project): void {
                // Again under the project row lock, which lifting takes too.
                if ($this->isHeld($project)) {
                    throw new AutomaticSuspensionHeldException;
                }

                $locked = $this->journal->lockOpenAbout($report, $project->id);
                $locked->project_control_request_id = $request->id;
                $this->journal->announceAgain($locked);
                $locked->save();

                $this->journal->record($locked, null, AbuseReportEventType::ProjectSuspended, self::REASON, [
                    'project_id' => $project->id,
                    'project_slug' => $project->slug,
                    'project_control_request_id' => $request->id,
                    'automatic' => true,
                ]);
            });
        } catch (AutomaticSuspensionHeldException|AbuseReportRuleException|HttpExceptionInterface) {
            // Somebody else suspended or lifted it, or closed the report, since the finding.
            return false;
        }

        return true;
    }

    /** Whether an admin lifted a suspension of the project lately. */
    private function isHeld(Project $project): bool
    {
        return ProjectControlRequest::query()
            ->where('project_id', $project->id)
            ->where('action', ProjectControlAction::Unsuspend)
            ->where('created_at', '>', CarbonImmutable::now()->subDays(DetectorRules::DECISION_HOLDS_DAYS))
            ->exists();
    }
}
