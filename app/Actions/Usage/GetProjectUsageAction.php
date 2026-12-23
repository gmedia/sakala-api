<?php

declare(strict_types=1);

namespace App\Actions\Usage;

use App\Actions\Project\MoveProjectToWorkspaceAction;
use App\Data\Usage\ComputeUsageData;
use App\Data\Usage\UsagePeriodData;
use App\Data\Usage\UsageReportData;
use App\Data\Usage\UsageReportDayData;
use App\Enums\UsageDayState;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\ProjectUsageDay;
use App\Services\Usage\UsageJournal;
use App\Support\Usage\UsageDay;
use Carbon\CarbonImmutable;

/**
 * The metered usage of one project per day. A day counted for the workspace
 * the project was moved out of belongs to that workspace: it is named as
 * such, without its figures. Its row goes when that workspace is deleted (a
 * class seat, some time after the move), so without a row the audit trail
 * decides, as it does for usage:meter; a missing row is never read as zero.
 */
final class GetProjectUsageAction
{
    public function __construct(private readonly UsageJournal $journal) {}

    public function handle(Project $project, UsagePeriodData $period): UsageReportData
    {
        $rows = ProjectUsageDay::query()
            ->where('project_id', $project->id)
            ->whereBetween('day', [$period->from->date, $period->to->date])
            ->get()
            ->keyBy('day');
        $movedAt = AuditEvent::query()
            ->where('action', MoveProjectToWorkspaceAction::AUDIT_ACTION)
            ->where('subject_type', Project::class)
            ->where('subject_id', $project->id)
            ->max('created_at');
        $movedAt = $movedAt === null ? null : CarbonImmutable::parse($movedAt);
        $days = [];

        foreach ($this->journal->read($period) as $date => ['state' => $state, 'entry' => $entry]) {
            $row = $rows->get($date);
            $wasElsewhere = $row === null
                // A day belongs to who owned the project at its end.
                ? $movedAt !== null && UsageDay::fromDate($date)->end->lessThanOrEqualTo($movedAt)
                : $row->workspace_id !== $project->workspace_id;

            $days[] = match (true) {
                ! $state->isCounted() => new UsageReportDayData($date, $state),
                $wasElsewhere => new UsageReportDayData($date, UsageDayState::Moved),
                default => new UsageReportDayData($date, $state, $entry?->computed_at, ComputeUsageData::ofDay($row)),
            };
        }

        return new UsageReportData($project->id, $period, $days);
    }
}
