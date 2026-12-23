<?php

declare(strict_types=1);

namespace App\Actions\Usage;

use App\Data\Usage\ComputeUsageData;
use App\Data\Usage\UsagePeriodData;
use App\Data\Usage\UsageReportData;
use App\Data\Usage\UsageReportDayData;
use App\Enums\UsageDayState;
use App\Models\Project;
use App\Models\ProjectUsageDay;
use App\Services\Usage\UsageJournal;

/**
 * The metered usage of one project per day. A day counted for the workspace
 * the project was moved out of belongs to that workspace: it is named as
 * such, without its figures.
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
        $days = [];

        foreach ($this->journal->read($period) as $date => ['state' => $state, 'entry' => $entry]) {
            $row = $rows->get($date);

            $days[] = match (true) {
                ! $state->isCounted() => new UsageReportDayData($date, $state),
                $row !== null && $row->workspace_id !== $project->workspace_id => new UsageReportDayData($date, UsageDayState::Moved),
                default => new UsageReportDayData($date, $state, $entry?->computed_at, ComputeUsageData::ofDay($row)),
            };
        }

        return new UsageReportData($project->id, $period, $days);
    }
}
