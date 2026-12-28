<?php

declare(strict_types=1);

namespace App\Actions\Agent;

use App\Data\Agent\EgressCountsData;
use App\Data\Agent\WorkloadEgressData;
use App\Enums\DeploymentStatus;
use App\Models\AgentNode;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\WorkloadEgressMinute;
use App\Services\Abuse\DetectorRules;
use Illuminate\Database\Eloquent\Builder;

/**
 * Store the minute of outbound connections a heartbeat carries, one row per
 * project. A node speaks only for projects it runs: whose active deployment is
 * on it, which is also where their jobs run, or whose deployment to it has started.
 * A deployment it once had does not count, or a node could get a project
 * suspended that lives elsewhere. A minute the API already has is skipped; the
 * node row lock keeps two heartbeats of one node
 * from storing it at once.
 *
 * Judging the minute waits until the heartbeat is committed
 * (DetectOutboundAbuseAction), so it can neither slow down nor fail one.
 */
final class RecordWorkloadEgressAction
{
    /** @return list<string> Projects that got a new minute. */
    public function handleWithinTransaction(AgentNode $agent, WorkloadEgressData $report): array
    {
        if (! DetectorRules::egressEnabled() || $report->projects === []) {
            return [];
        }

        $endedAt = (new WorkloadEgressMinute)->fromDateTime($report->endedAt);
        $stored = WorkloadEgressMinute::query()
            ->where('agent_node_id', $agent->id)
            ->where('ended_at', $endedAt)
            ->pluck('project_id');

        /** @var list<string> $projectIds */
        $projectIds = Project::query()
            ->whereKey(array_keys($report->projects))
            ->whereKeyNot($stored)
            ->where(static fn (Builder $query) => $query
                ->whereIn('active_deployment_id', Deployment::query()->select('id')->where('agent_node_id', $agent->id))
                ->orWhereIn('id', Deployment::query()->select('project_id')->where('agent_node_id', $agent->id)->active()->whereNot('status', DeploymentStatus::Queued)))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        if ($projectIds === []) {
            return [];
        }

        WorkloadEgressMinute::query()->insert(array_map(
            fn (string $projectId): array => $this->row($agent, $projectId, $endedAt, $report, $report->projects[mb_strtolower($projectId)]),
            $projectIds,
        ));

        return $projectIds;
    }

    /** @return array<string, mixed> */
    private function row(AgentNode $agent, string $projectId, ?string $endedAt, WorkloadEgressData $report, EgressCountsData $counts): array
    {
        return [
            'project_id' => $projectId,
            'agent_node_id' => $agent->id,
            'ended_at' => $endedAt,
            'observed_seconds' => $report->observedSeconds,
            'lost_events' => $report->lostEvents,
            'containers' => $counts->containers,
            'new_conns' => $counts->newConns,
            'distinct_dst_ips' => $counts->ips,
            'distinct_dst_pairs' => $counts->pairs,
            'distinct_dst_ports' => $counts->ports,
            'off_web_pairs' => $counts->offWebPairs,
            'distinct_capped' => $counts->capped,
            'top_dst_ports' => json_encode($counts->topPorts, JSON_THROW_ON_ERROR),
        ];
    }
}
