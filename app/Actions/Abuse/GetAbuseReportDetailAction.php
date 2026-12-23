<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Data\Abuse\AbuseReportDetailData;
use App\Models\AbuseReport;
use App\Services\Abuse\OwnedProjects;

/** One report with its timeline, the project it is about, and everything the actions on it can reach. */
final class GetAbuseReportDetailAction
{
    public function __construct(
        private readonly OwnedProjects $ownedProjects,
    ) {}

    public function handle(AbuseReport $report): AbuseReportDetailData
    {
        $report->load([
            'project.workspace.buckets' => fn ($buckets) => $buckets->orderBy('name'),
            'project.workspace.valkeys' => fn ($valkeys) => $valkeys->orderBy('name'),
            'project.domains' => fn ($domains) => $domains->orderBy('hostname'),
            'assignee:id,name',
            'resolver:id,name',
            'original:id,reference',
            'events' => fn ($events) => $events->orderBy('id'),
            'events.actor:id,name',
        ]);

        $owners = [];

        foreach ($report->project?->workspace?->owners() ?? [] as $owner) {
            $owners[] = ['user' => $owner, 'projects' => $this->ownedProjects->of($owner)];
        }

        return new AbuseReportDetailData($report, $owners);
    }
}
