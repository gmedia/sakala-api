<?php

declare(strict_types=1);

use App\Models\AgentNode;
use App\Models\Project;
use App\Models\WorkloadEgressMinute;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

/** The egress detector switched on, with automatic suspension when asked. */
function enableEgressDetector(bool $suspends = false): void
{
    enableAbuseReports();
    config(['sakala.abuse_detectors.egress.enabled' => true, 'sakala.abuse_detectors.egress.auto_suspend' => $suspends]);
}

/**
 * Counts of one container in one minute, as the node sends them.
 *
 * @param  array<int|string, int>  $ports  Connections by port, `udp/53` for another protocol than TCP.
 */
function egressCounts(int $conns, int $ips, int $pairs, int $distinctPorts, array $ports, bool $capped = false): array
{
    arsort($ports);
    $top = [];

    foreach (array_slice($ports, 0, 5, preserve_keys: true) as $port => $portConns) {
        [$protocol, $number] = str_contains((string) $port, '/') ? explode('/', (string) $port) : ['tcp', $port];
        $top[] = ['protocol' => $protocol, 'port' => (int) $number, 'new_conns' => $portConns];
    }

    return ['new_conns' => $conns, 'distinct_dst_ips' => $ips, 'distinct_dst_pairs' => $pairs, 'distinct_dst_ports' => $distinctPorts, 'distinct_capped' => $capped, 'top_dst_ports' => $top];
}

/** `nmap -sT` against one host at the 10 connections per second the node's rate limit lets through. */
function scanCounts(int $conns = 600): array
{
    return egressCounts($conns, 1, $conns, $conns, [22 => 1, 80 => 1, 443 => 1, 3306 => 1, 5432 => 1]);
}

/**
 * @param  list<array<string, mixed>>  $items
 * @param  array<string, mixed>  $minute
 */
function egressReport(array $items, ?CarbonImmutable $endedAt = null, array $minute = []): array
{
    $endedAt ??= CarbonImmutable::now();
    $window = [
        'started_at' => $endedAt->subMinute()->toIso8601ZuluString(),
        'ended_at' => $endedAt->toIso8601ZuluString(),
        'observed_seconds' => 60,
        'lost_events' => 0,
        ...$minute,
    ];

    return ['last_minute' => $window, 'last_10_minutes' => $window, 'node' => ['new_conns' => 0], 'items' => $items];
}

/** @param  array<string, mixed>  $counts */
function egressItem(Project $project, array $counts, int $replica = 0): array
{
    return ['project_id' => $project->id, 'deployment_id' => null, 'replica' => $replica, 'last_minute' => $counts, 'last_10_minutes' => null];
}

function sendEgress(AgentNode $node, mixed $report): TestResponse
{
    $payload = heartbeatPayload(['capabilities' => ['docker-runtime', 'egress-watch']]);
    $payload['metadata']['workloads']['egress'] = $report;
    $payload['metadata']['detail_counts']['egress'] = 1;

    return test()->withHeaders(idleSleepHeaders($node))->postJson('/api/agent/v1/heartbeat', $payload);
}

/** Heartbeats a minute apart in which one container of the project has these counts; time moves on. */
function sendEgressMinutes(AgentNode $node, Project $project, array $counts, int $minutes): void
{
    for ($i = 0; $i < $minutes; $i++) {
        test()->travel(1)->minutes();
        sendEgress($node, egressReport([egressItem($project, $counts)]))->assertOk();
    }
}

/** A stored minute that is not saved, for the classifier. */
function egressMinute(CarbonImmutable $endedAt, int $offWeb = 0, int $pairs = 0, int $ips = 0, int $observed = 60, ?int $lost = 0): WorkloadEgressMinute
{
    return new WorkloadEgressMinute([
        'ended_at' => $endedAt,
        'observed_seconds' => $observed,
        'lost_events' => $lost,
        'containers' => 1,
        'new_conns' => max($pairs, $offWeb),
        'distinct_dst_ips' => $ips,
        'distinct_dst_pairs' => max($pairs, $offWeb),
        'distinct_dst_ports' => 1,
        'off_web_pairs' => $offWeb,
        'distinct_capped' => false,
        'top_dst_ports' => [],
    ]);
}
