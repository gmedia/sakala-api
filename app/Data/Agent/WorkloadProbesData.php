<?php

declare(strict_types=1);

namespace App\Data\Agent;

use App\Enums\UptimeFailureReason;
use App\Enums\UptimeProbeOutcome;
use Carbon\CarbonImmutable;

/**
 * One round of uptime checks from a node, heartbeat
 * `metadata.workloads.probes`: one item per web deployment it serves, sent
 * only in the first heartbeat after the round. Which of them count is
 * RecordWorkloadProbesAction's call.
 */
final readonly class WorkloadProbesData
{
    /**
     * @param  list<array{project_id: string, deployment_id: string, checked_at: CarbonImmutable, outcome: UptimeProbeOutcome, status_code: int|null, failure: UptimeFailureReason|null, duration_ms: int}>  $probes  IDs lowercase, times UTC, oldest first.
     */
    public function __construct(
        public array $probes,
    ) {}

    /**
     * @param  list<array{project_id: string, deployment_id: string, checked_at: string, outcome: string, status_code: int|null, failure: string|null, duration_ms: int}>  $items
     */
    public static function fromReport(array $items): self
    {
        $probes = array_map(static fn (array $item): array => [
            'project_id' => mb_strtolower($item['project_id']),
            'deployment_id' => mb_strtolower($item['deployment_id']),
            'checked_at' => CarbonImmutable::parse($item['checked_at'])->utc(),
            'outcome' => UptimeProbeOutcome::from($item['outcome']),
            'status_code' => $item['status_code'] === null ? null : (int) $item['status_code'],
            'failure' => $item['failure'] === null ? null : UptimeFailureReason::from($item['failure']),
            'duration_ms' => (int) $item['duration_ms'],
        ], $items);

        usort($probes, static fn (array $a, array $b): int => $a['checked_at'] <=> $b['checked_at']);

        return new self($probes);
    }

    public function downCount(): int
    {
        return count(array_filter($this->probes, static fn (array $probe): bool => $probe['outcome'] === UptimeProbeOutcome::Down));
    }
}
