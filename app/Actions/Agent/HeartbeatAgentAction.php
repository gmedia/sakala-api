<?php

declare(strict_types=1);

namespace App\Actions\Agent;

use App\Actions\Abuse\DetectOutboundAbuseAction;
use App\Actions\Bucket\RecordBucketSizesAction;
use App\Actions\Database\RecordDatabaseSizesAction;
use App\Actions\Usage\RecordNodeCapacityAction;
use App\Actions\Valkey\RecordValkeyUsageAction;
use App\Data\Agent\AgentHeartbeatData;
use App\Models\AgentNode;
use App\Services\Usage\UsagePolicy;
use App\Support\Database\RowLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class HeartbeatAgentAction
{
    public function __construct(
        private readonly AssignPendingCommandsAction $assignPendingCommands,
        private readonly ReconcileCrashedWorkloadsAction $reconcileCrashedWorkloads,
        private readonly RecordWorkloadTrafficAction $recordWorkloadTraffic,
        private readonly RecordWorkloadReplicasAction $recordWorkloadReplicas,
        private readonly RecordWorkloadMetricsAction $recordWorkloadMetrics,
        private readonly RecordDatabaseSizesAction $recordDatabaseSizes,
        private readonly RecordBucketSizesAction $recordBucketSizes,
        private readonly RecordWorkerCrashesAction $recordWorkerCrashes,
        private readonly RecordValkeyUsageAction $recordValkeyUsage,
        private readonly RecordWorkloadProbesAction $recordWorkloadProbes,
        private readonly RecordNodeCapacityAction $recordNodeCapacity,
        private readonly RecordWorkloadEgressAction $recordWorkloadEgress,
        private readonly DetectOutboundAbuseAction $detectOutboundAbuse,
    ) {}

    public function handle(
        AgentNode $agent,
        AgentHeartbeatData $data,
    ): AgentNode {
        $egressProjects = [];
        $agent = DB::transaction(function () use ($agent, $data, &$egressProjects): AgentNode {
            // FOR NO KEY UPDATE, like every row lock below: it still serialises
            // heartbeats, claims, and admin changes of this node, but lets a
            // command insert check its foreign key to the node. A transaction
            // that holds a project and creates a command for this node would
            // otherwise wait here while this heartbeat waits for the project.
            /** @var AgentNode $agent */
            $agent = AgentNode::query()
                ->lock(RowLock::NO_KEY_UPDATE)
                ->findOrFail($agent->id);
            $now = CarbonImmutable::now();

            // Before the update: it needs the previous heartbeat's time and count.
            if (UsagePolicy::enabled()) {
                $this->recordNodeCapacity->handleWithinTransaction($agent, $data, $now);
            }

            $agent->update([
                'hostname' => $data->hostname,
                'runtime_network' => $data->runtimeNetwork,
                'capabilities' => $data->capabilities,
                'metadata' => $data->metadata,
                'status' => $data->status,
                'protocol_version' => $data->protocolVersion,
                'last_seen_at' => $now,
            ]);

            // Store rows before any project: every Valkey path locks the
            // store before the projects attached to it (ADR-023).
            if ($data->valkeyUsage !== null) {
                $this->recordValkeyUsage->handleWithinTransaction($agent, $data->valkeyUsage);
            }

            if ($data->crashedWorkloads !== null) {
                $this->reconcileCrashedWorkloads->handleWithinTransaction($agent, $data->crashedWorkloads);
                $this->recordWorkerCrashes->handleWithinTransaction($agent, $data->crashedWorkloads);
            }

            // After the crash report: a project it marks crashed is not
            // monitored, so its failed checks open no incident and send no
            // down email next to the crash email.
            if ($data->workloadProbes !== null) {
                $this->recordWorkloadProbes->handleWithinTransaction($agent, $data->workloadProbes);
            }

            if ($data->workloadTraffic !== null) {
                $this->recordWorkloadTraffic->handleWithinTransaction($agent, $data->workloadTraffic);
            }

            if ($data->workloadReplicas !== null) {
                $this->recordWorkloadReplicas->handleWithinTransaction($agent, $data->workloadReplicas);
            }

            if ($data->workloadMetrics !== null) {
                $this->recordWorkloadMetrics->handleWithinTransaction($agent, $data->workloadMetrics);
            }

            if ($data->databaseSizes !== null) {
                $this->recordDatabaseSizes->handleWithinTransaction($agent, $data->databaseSizes);
            }

            if ($data->bucketSizes !== null) {
                $this->recordBucketSizes->handleWithinTransaction($agent, $data->bucketSizes);
            }

            if ($data->workloadEgress !== null) {
                $egressProjects = $this->recordWorkloadEgress->handleWithinTransaction($agent, $data->workloadEgress);
            }

            return $agent->refresh();
        });

        // After the commit: it locks projects and may suspend one, which the
        // heartbeat must neither wait for nor fail with.
        if ($data->workloadEgress !== null) {
            $this->detectOutboundAbuse->handle($agent, $egressProjects, $data->workloadEgress->endedAt);
        }

        // A node that just came back (or gained capabilities) should pick up
        // waiting pinned work without waiting for the scheduler sweep.
        $this->assignPendingCommands->handle(onlyFor: $agent, limit: 10);

        return $agent;
    }
}
