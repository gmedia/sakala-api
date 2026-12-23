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
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Compares, per node and day, what was metered with what the node itself
 * showed (docs/USAGE_METERING.md). Only as good as the day was seen: below
 * UsagePolicy::MIN_COVERAGE a difference proves nothing and is `incomplete`.
 */
final class UsageReconciler
{
    /** Chance alone goes past three standard deviations about once in 370 days. */
    private const SAMPLING_DEVIATIONS = 3;

    /**
     * Rows for `usage_reconciliations`, without the day.
     *
     * @return list<array{agent_node_id: string, metric: string, metered: float|null, observed: float|null, observed_margin: float|null, variance_ratio: float|null, coverage_ratio: float, status: string}>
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
                    margin: self::jobMarginMinutes($node),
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
     * job time is metered on its own. What is taken off is the time their
     * containers ran, not the longer time from claim to finish.
     */
    private static function observedContainerMinutes(NodeUsageData $node): float
    {
        return max(0, $node->activeWorkloadSeconds - $node->jobContainerSeconds) / CarbonInterface::SECONDS_PER_MINUTE;
    }

    /**
     * How far the observed minutes may be off because of jobs. The node counts
     * its containers once per heartbeat and that count stands until the next,
     * so a job shorter than the gap counts as a whole gap or not at all. That
     * is right on average, with a standard deviation of at most half a gap
     * per job, which grows with the square root of their number.
     *
     * That needs heartbeats that fall anywhere in a job. When their gap nearly
     * divides a minute, the jobs of an every-minute schedule are met at the
     * same point again and again, and their errors add up instead: for as many
     * jobs as it takes the heartbeats to drift by one gap. Added to both is
     * the container time that is not known.
     */
    private static function jobMarginMinutes(NodeUsageData $node): float
    {
        $gap = $node->heartbeatCount === 0 ? 0 : $node->coveredSeconds / $node->heartbeatCount;
        $sampling = self::SAMPLING_DEVIATIONS * $gap / 2 * sqrt($node->jobRuns);
        $inStep = $gap / 2 * self::jobsInStep($gap, $node->jobRuns);

        return ($sampling + $inStep + $node->jobContainerDoubtSeconds) / CarbonInterface::SECONDS_PER_MINUTE;
    }

    /** How many jobs in a row, one a minute, the heartbeats meet at nearly the same point. */
    private static function jobsInStep(int|float $gap, int $jobs): float
    {
        if ($gap <= 0) {
            return 0.0;
        }

        $drift = abs(CarbonInterface::SECONDS_PER_MINUTE - round(CarbonInterface::SECONDS_PER_MINUTE / $gap) * $gap);

        // Compared as a product, because a gap that divides a minute has no drift.
        return $drift * $jobs <= $gap ? (float) $jobs : $gap / $drift;
    }

    /**
     * The last snapshot of the day with both sides, so the two numbers are
     * from the same moment.
     *
     * @return list<array{agent_node_id: string, metric: string, metered: float|null, observed: float|null, observed_margin: float|null, variance_ratio: float|null, coverage_ratio: float, status: string}>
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

    /** @return array{agent_node_id: string, metric: string, metered: float|null, observed: float|null, observed_margin: float|null, variance_ratio: float|null, coverage_ratio: float, status: string} */
    private function row(string $nodeId, UsageReconciliationMetric $metric, int|float|null $metered, int|float|null $observed, float $coverage, ?float $margin = null): array
    {
        $known = $metered !== null && $observed !== null;
        $status = match (true) {
            ! $known, $coverage < UsagePolicy::MIN_COVERAGE => UsageReconciliationStatus::Incomplete,
            default => self::judge(abs($metered - $observed), self::tolerance($metric, $observed), $margin ?? 0.0),
        };

        return [
            'agent_node_id' => $nodeId,
            'metric' => $metric->value,
            'metered' => $metered === null ? null : round($metered, 2),
            'observed' => $observed === null ? null : round($observed, 2),
            'observed_margin' => $margin === null ? null : round($margin, 2),
            'variance_ratio' => $known ? UsageRatio::variance($metered, $observed) : null,
            'coverage_ratio' => UsageRatio::share($coverage),
            'status' => $status->value,
        ];
    }

    /**
     * The limit stays the limit. Only where the observed side is less precise
     * than the limit itself can a small difference prove nothing, neither
     * that the metering is right nor that it is wrong.
     */
    private static function judge(float $difference, float $tolerance, float $margin): UsageReconciliationStatus
    {
        return match (true) {
            $margin <= $tolerance => $difference <= $tolerance ? UsageReconciliationStatus::Ok : UsageReconciliationStatus::Over,
            $difference > $tolerance + $margin => UsageReconciliationStatus::Over,
            default => UsageReconciliationStatus::Incomplete,
        };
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
