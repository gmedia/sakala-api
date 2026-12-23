<?php

declare(strict_types=1);

namespace App\Actions\Usage;

use App\Actions\Agent\RecordWorkloadMetricsAction;
use App\Data\Agent\AgentHeartbeatData;
use App\Data\Agent\WorkloadMetricsData;
use App\Data\Usage\NodeCapacityHourData;
use App\Models\AgentNode;
use App\Models\AgentNodeCapacityHour;
use Carbon\CarbonImmutable;

/**
 * Adds one heartbeat to the node's capacity hours: the time since the
 * previous heartbeat, the containers it ran in that time, and whether the
 * heartbeat carries a metrics sample. This is what tells "no container ran"
 * from "nobody looked", and what metered minutes are checked against.
 *
 * Called under the node row lock, which serialises the heartbeats of a node,
 * and before that row is updated: the previous heartbeat's time and container
 * count are still on it. One read and one upsert per heartbeat.
 */
final class RecordNodeCapacityAction
{
    public function handleWithinTransaction(AgentNode $agent, AgentHeartbeatData $data, CarbonImmutable $now): void
    {
        $now = $now->utc()->startOfSecond();
        $hours = $this->coveredHours($agent, $now);

        $current = $this->hour($hours, $now);
        $current->heartbeatCount = 1;
        $current->databaseBytes = $data->databaseSizes === null ? null : array_sum($data->databaseSizes->bytesByName);
        $current->bucketBytes = $data->bucketSizes === null ? null : array_sum($data->bucketSizes->bytesByName);

        $sampledMinute = $data->workloadMetrics === null ? null : $this->sampledMinute($data->workloadMetrics, $now);

        if ($sampledMinute !== null) {
            $this->hour($hours, $sampledMinute)->sampledMinute = $sampledMinute;
        }

        $this->store($agent, $hours);
    }

    /**
     * The container count of the previous heartbeat holds until this one. A
     * longer gap than the offline limit, or an unknown count, is not covered.
     *
     * @return array<int, NodeCapacityHourData>
     */
    private function coveredHours(AgentNode $agent, CarbonImmutable $now): array
    {
        $from = $agent->last_seen_at?->utc()->startOfSecond();
        $active = $agent->capacity()->activeWorkloads;
        $hours = [];

        if ($from === null
            || $active === null
            || $now->getTimestamp() - $from->getTimestamp() > (int) config('sakala.agent.offline_after_seconds')) {
            return $hours;
        }

        while ($from->lessThan($now)) {
            $to = $from->startOfHour()->addHour()->min($now);
            $seconds = $to->getTimestamp() - $from->getTimestamp();
            $hour = $this->hour($hours, $from);
            $hour->coveredSeconds += $seconds;
            $hour->activeWorkloadSeconds += $active * $seconds;
            $from = $to;
        }

        return $hours;
    }

    /**
     * The minute the metric rows of this sample are in. An empty sample has
     * no time of its own and counts as taken now; one too old to be stored
     * does not count.
     */
    private function sampledMinute(WorkloadMetricsData $report, CarbonImmutable $now): ?CarbonImmutable
    {
        $sampledAt = null;

        foreach ($report->samples as $sample) {
            $sampledAt = $sampledAt === null ? $sample['sampled_at'] : $sampledAt->max($sample['sampled_at']);
        }

        $sampledAt = ($sampledAt ?? $now)->min($now);

        return $sampledAt->lessThan($now->subSeconds(RecordWorkloadMetricsAction::MAX_SAMPLE_AGE_SECONDS))
            ? null
            : $sampledAt->startOfMinute();
    }

    /** @param  array<int, NodeCapacityHourData>  $hours  By the timestamp of their start. */
    private function hour(array &$hours, CarbonImmutable $moment): NodeCapacityHourData
    {
        $start = $moment->startOfHour();

        return $hours[$start->getTimestamp()] ??= new NodeCapacityHourData($start);
    }

    /**
     * Read, add, and write whole rows: the node row lock keeps every other
     * heartbeat of the node out. `metrics_rolled_up_at` belongs to the metric
     * roll-up and is never written here.
     *
     * @param  array<int, NodeCapacityHourData>  $hours
     */
    private function store(AgentNode $agent, array $hours): void
    {
        $model = new AgentNodeCapacityHour;
        $stored = AgentNodeCapacityHour::query()
            ->where('agent_node_id', $agent->id)
            ->whereIn('hour', array_map(static fn (NodeCapacityHourData $hour): string => (string) $model->fromDateTime($hour->hour), array_values($hours)))
            ->get()
            ->keyBy(static fn (AgentNodeCapacityHour $row): int => $row->hour->getTimestamp());
        $rows = [];

        foreach ($hours as $timestamp => $hour) {
            $existing = $stored->get($timestamp);
            $lastMinute = $existing?->last_sampled_minute;
            $isNewMinute = $hour->sampledMinute !== null && ($lastMinute === null || $hour->sampledMinute->greaterThan($lastMinute));

            $rows[] = [
                'agent_node_id' => $agent->id,
                'hour' => $model->fromDateTime($hour->hour),
                'heartbeat_count' => ($existing->heartbeat_count ?? 0) + $hour->heartbeatCount,
                'covered_seconds' => ($existing->covered_seconds ?? 0) + $hour->coveredSeconds,
                'active_workload_seconds' => ($existing->active_workload_seconds ?? 0) + $hour->activeWorkloadSeconds,
                'sampled_minutes' => ($existing->sampled_minutes ?? 0) + ($isNewMinute ? 1 : 0),
                'last_sampled_minute' => $model->fromDateTime($isNewMinute ? $hour->sampledMinute : $lastMinute),
                'database_bytes' => $hour->databaseBytes ?? $existing?->database_bytes,
                'bucket_bytes' => $hour->bucketBytes ?? $existing?->bucket_bytes,
            ];
        }

        AgentNodeCapacityHour::query()->upsert($rows, AgentNodeCapacityHour::UNIQUE_BY);
    }
}
