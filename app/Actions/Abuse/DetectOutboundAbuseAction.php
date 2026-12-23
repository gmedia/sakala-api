<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Enums\AbuseDetectorRule;
use App\Models\AgentNode;
use App\Models\WorkloadEgressMinute;
use App\Services\Abuse\DetectorReports;
use App\Services\Abuse\DetectorRules;
use App\Services\Abuse\EgressClassifier;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Judges the minute a heartbeat just stored, after its commit. A failure is
 * reported and costs one look: the next minute is judged together with this
 * one.
 */
final class DetectOutboundAbuseAction
{
    public function __construct(
        private readonly EgressClassifier $classifier,
        private readonly DetectorReports $reports,
        private readonly SuspendScanningProjectAction $suspend,
    ) {}

    /** @param  list<string>  $projectIds  Projects with a new minute that ended at $endedAt. */
    public function handle(AgentNode $node, array $projectIds, CarbonImmutable $endedAt): void
    {
        if ($projectIds === [] || ! DetectorRules::egressEnabled()) {
            return;
        }

        try {
            $minutes = WorkloadEgressMinute::query()
                ->whereIn('project_id', $projectIds)
                ->where('agent_node_id', $node->id)
                ->where('ended_at', '<=', $endedAt)
                ->where('ended_at', '>', $endedAt->subMinutes(DetectorRules::FANOUT_WINDOW_MINUTES))
                ->orderBy('ended_at')
                ->get()
                ->groupBy('project_id');
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        foreach ($projectIds as $projectId) {
            try {
                $this->judge($projectId, array_values($minutes->get($projectId)?->all() ?? []));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /** @param  list<WorkloadEgressMinute>  $minutes */
    private function judge(string $projectId, array $minutes): void
    {
        $finding = $this->classifier->classify($minutes);

        if ($finding === null) {
            return;
        }

        $report = $this->reports->record($projectId, $finding);
        $project = $report?->project;

        if ($report !== null && $project !== null && $finding->rule === AbuseDetectorRule::ScanSevere) {
            $this->suspend->handle($report, $project);
        }
    }
}
