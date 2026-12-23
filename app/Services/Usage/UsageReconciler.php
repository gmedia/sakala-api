<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Data\Usage\DayUsageData;
use App\Data\Usage\NodeUsageData;
use App\Enums\UsageReconciliationMetric;
use App\Enums\UsageReconciliationStatus;
use App\Enums\UsageStorageKind;
use App\Models\AgentNodeStorageSample;
use App\Support\Usage\UsageDay;
use App\Support\Usage\UsageRatio;
use Illuminate\Support\Collection;

/**
 * Compares, per node and day, what was metered with what the node itself
 * showed (docs/USAGE_METERING.md). Only as good as the day was seen: below
 * UsagePolicy::MIN_COVERAGE a difference proves nothing and is `incomplete`.
 */
final class UsageReconciler
{
    /**
     * Rows for `usage_reconciliations`, without the day.
     *
     * @return list<array{agent_node_id: string, metric: string, metered: float|null, observed: float|null, variance_ratio: float|null, coverage_ratio: float, status: string}>
     */
    public function compare(UsageDay $day, DayUsageData $usage): array
    {
        $rows = [];

        foreach ($usage->nodes() as $nodeId => $node) {
            $contact = $node->coveredSeconds / UsageDay::SECONDS;

            if ($node->coveredSeconds > 0 || $node->containerMinutes > 0 || $node->hasLiveDeployment) {
                $rows[] = $this->row(
                    $nodeId,
                    UsageReconciliationMetric::ContainerMinutes,
                    metered: $node->containerMinutes,
                    observed: self::observedContainerMinutes($node),
                    coverage: min($contact, $node->sampledMinutes / UsageDay::MINUTES),
                );
            }

            // Builds are timed by reports of their own, so sampling gaps do not matter.
            if ($node->buildSeconds > 0 || $node->observedBuildSeconds > 0) {
                $rows[] = $this->row(
                    $nodeId,
                    UsageReconciliationMetric::BuildSeconds,
                    metered: $node->buildSeconds,
                    observed: $node->hasUnobservedBuild ? null : $node->observedBuildSeconds,
                    coverage: $contact,
                );
            }
        }

        return [...$rows, ...$this->storage($day)];
    }

    /**
     * The node counts every running container, job containers included, while
     * job time is metered on its own.
     */
    private static function observedContainerMinutes(NodeUsageData $node): float
    {
        return max(0, $node->activeWorkloadSeconds - $node->jobSeconds) / 60;
    }

    /**
     * The last snapshot of the day with both sides, so the two numbers are
     * from the same moment.
     *
     * @return list<array{agent_node_id: string, metric: string, metered: float|null, observed: float|null, variance_ratio: float|null, coverage_ratio: float, status: string}>
     */
    private function storage(UsageDay $day): array
    {
        $rows = [];
        $samples = AgentNodeStorageSample::query()
            ->where('hour', '>=', $day->start)
            ->where('hour', '<', $day->end)
            ->orderBy('hour')
            ->get();

        foreach ([
            [UsageStorageKind::Database, UsageReconciliationMetric::DatabaseBytes],
            [UsageStorageKind::Bucket, UsageReconciliationMetric::BucketBytes],
        ] as [$kind, $metric]) {
            /** @var Collection<int, AgentNodeStorageSample> $onNode */
            foreach ($samples->where('kind', $kind)->groupBy('agent_node_id') as $nodeId => $onNode) {
                $complete = $onNode->filter(static fn (AgentNodeStorageSample $sample): bool => $sample->attributed_bytes !== null && $sample->reported_bytes !== null);
                $last = $complete->last();

                $rows[] = $this->row(
                    (string) $nodeId,
                    $metric,
                    metered: $last?->attributed_bytes,
                    observed: $last?->reported_bytes,
                    coverage: $complete->count() / UsageDay::HOURS,
                );
            }
        }

        return $rows;
    }

    /** @return array{agent_node_id: string, metric: string, metered: float|null, observed: float|null, variance_ratio: float|null, coverage_ratio: float, status: string} */
    private function row(string $nodeId, UsageReconciliationMetric $metric, int|float|null $metered, int|float|null $observed, float $coverage): array
    {
        $known = $metered !== null && $observed !== null;
        $status = match (true) {
            ! $known, $coverage < UsagePolicy::MIN_COVERAGE => UsageReconciliationStatus::Incomplete,
            abs($metered - $observed) <= self::tolerance($metric, $observed) => UsageReconciliationStatus::Ok,
            default => UsageReconciliationStatus::Over,
        };

        return [
            'agent_node_id' => $nodeId,
            'metric' => $metric->value,
            'metered' => $metered === null ? null : round($metered, 2),
            'observed' => $observed === null ? null : round($observed, 2),
            'variance_ratio' => $known ? UsageRatio::variance($metered, $observed) : null,
            'coverage_ratio' => UsageRatio::share($coverage),
            'status' => $status->value,
        ];
    }

    private static function tolerance(UsageReconciliationMetric $metric, int|float $observed): float
    {
        return match ($metric) {
            UsageReconciliationMetric::ContainerMinutes,
            UsageReconciliationMetric::BuildSeconds => $observed * UsagePolicy::MAX_TIME_VARIANCE,
            UsageReconciliationMetric::DatabaseBytes,
            UsageReconciliationMetric::BucketBytes => max($observed * UsagePolicy::MAX_STORAGE_VARIANCE, UsagePolicy::MAX_STORAGE_VARIANCE_BYTES),
        };
    }
}
