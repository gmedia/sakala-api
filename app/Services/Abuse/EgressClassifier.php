<?php

declare(strict_types=1);

namespace App\Services\Abuse;

use App\Data\Abuse\DetectorFindingData;
use App\Enums\AbuseDetectorRule;
use App\Enums\AbuseReportSeverity;
use App\Models\WorkloadEgressMinute;

/**
 * Judges the newest minute of a project together with the ones before it. The
 * counts are lower bounds, so lost events or a gap never make a project look
 * worse; they only mean that a low count proves nothing.
 */
final class EgressClassifier
{
    private const MINUTE_SECONDS = 60;

    /** How far a report may drift from the full minute. */
    private const DRIFT_SECONDS = 30;

    /** @param  list<WorkloadEgressMinute>  $minutes  Of one project on one node, oldest first. */
    public function classify(array $minutes): ?DetectorFindingData
    {
        if ($minutes === []) {
            return null;
        }

        $newest = $minutes[array_key_last($minutes)];
        $severe = $this->severeStreak($minutes);

        if (count($severe) >= DetectorRules::SEVERE_MINUTES) {
            return $this->finding(AbuseDetectorRule::ScanSevere, AbuseReportSeverity::High, $severe, DetectorRules::SEVERE_MINUTES);
        }

        $suspect = array_values(array_filter(
            $this->since($minutes, $newest, DetectorRules::SUSPECT_WINDOW_MINUTES),
            fn (WorkloadEgressMinute $minute): bool => $this->isSuspect($minute),
        ));

        // One severe minute is enough: without the rate limit a scan of a thousand ports is over within it.
        if ($suspect !== [] && $this->isSuspect($newest) && ($severe !== [] || count($suspect) >= DetectorRules::SUSPECT_MINUTES)) {
            return $this->finding(AbuseDetectorRule::ScanSuspect, AbuseReportSeverity::Medium, $suspect, $severe !== [] ? 1 : DetectorRules::SUSPECT_MINUTES);
        }

        $fanout = array_values(array_filter(
            $this->since($minutes, $newest, DetectorRules::FANOUT_WINDOW_MINUTES),
            static fn (WorkloadEgressMinute $minute): bool => $minute->distinct_dst_ips >= DetectorRules::fanoutIps(),
        ));

        return $newest->distinct_dst_ips >= DetectorRules::fanoutIps() && count($fanout) >= DetectorRules::FANOUT_MINUTES
            ? $this->finding(AbuseDetectorRule::FanoutSustained, AbuseReportSeverity::Low, $fanout, DetectorRules::FANOUT_MINUTES)
            : null;
    }

    /**
     * The severe minutes in a row up to the newest one, which must be severe
     * itself. One missing or incomplete minute is allowed in between.
     *
     * @param  non-empty-list<WorkloadEgressMinute>  $minutes
     * @return list<WorkloadEgressMinute>
     */
    private function severeStreak(array $minutes): array
    {
        $streak = [];
        $previous = null;
        $missing = 0;

        foreach (array_reverse($minutes) as $minute) {
            if ($previous !== null) {
                $gap = (int) round(($previous->ended_at->getTimestamp() - $minute->ended_at->getTimestamp()) / self::MINUTE_SECONDS) - 1;
                $missing += max(0, $gap);
            }

            $isSevere = $this->isSevere($minute);

            if (! $isSevere) {
                if ($streak === [] || $this->isComplete($minute)) {
                    break;
                }

                $missing++;
            }

            if ($missing > 1) {
                break;
            }

            if ($isSevere) {
                array_unshift($streak, $minute);
            }

            $previous = $minute;
        }

        return $streak;
    }

    /**
     * @param  list<WorkloadEgressMinute>  $minutes
     * @return list<WorkloadEgressMinute>
     */
    private function since(array $minutes, WorkloadEgressMinute $newest, int $window): array
    {
        $after = $newest->ended_at->subSeconds($window * self::MINUTE_SECONDS - self::DRIFT_SECONDS);

        return array_values(array_filter($minutes, static fn (WorkloadEgressMinute $minute): bool => $minute->ended_at->greaterThan($after)));
    }

    private function isSuspect(WorkloadEgressMinute $minute): bool
    {
        return $this->isSevere($minute)
            || $minute->distinct_dst_pairs >= DetectorRules::suspectPairs()
            || $minute->distinct_dst_ips >= DetectorRules::suspectIps();
    }

    private function isSevere(WorkloadEgressMinute $minute): bool
    {
        return $minute->off_web_pairs >= DetectorRules::severeOffWebPairs();
    }

    private function isComplete(WorkloadEgressMinute $minute): bool
    {
        return $minute->observed_seconds >= DetectorRules::COMPLETE_MINUTE_SECONDS && $minute->lost_events === 0;
    }

    /**
     * @param  non-empty-list<WorkloadEgressMinute>  $minutes
     * @param  int  $needed  How many of them the rule asks for.
     */
    private function finding(AbuseDetectorRule $rule, AbuseReportSeverity $severity, array $minutes, int $needed): DetectorFindingData
    {
        $newest = $minutes[array_key_last($minutes)];
        $first = $minutes[max(0, count($minutes) - $needed)] ?? $newest;

        return new DetectorFindingData(
            rule: $rule,
            severity: $severity,
            startedAt: $minutes[0]->ended_at->subSeconds(self::MINUTE_SECONDS),
            endedAt: $newest->ended_at,
            restsOnFrom: $first->ended_at->subSeconds(self::MINUTE_SECONDS),
            thresholds: match ($rule) {
                AbuseDetectorRule::ScanSevere => ['off_web_pairs' => DetectorRules::severeOffWebPairs(), 'minutes' => DetectorRules::SEVERE_MINUTES],
                AbuseDetectorRule::FanoutSustained => ['distinct_dst_ips' => DetectorRules::fanoutIps(), 'minutes' => DetectorRules::FANOUT_MINUTES],
                default => ['distinct_dst_pairs' => DetectorRules::suspectPairs(), 'distinct_dst_ips' => DetectorRules::suspectIps(), 'off_web_pairs' => DetectorRules::severeOffWebPairs(), 'minutes' => DetectorRules::SUSPECT_MINUTES],
            },
            minutes: array_map(static fn (WorkloadEgressMinute $minute): array => [
                'ended_at' => $minute->ended_at->toIso8601ZuluString(),
                'observed_seconds' => $minute->observed_seconds,
                'lost_events' => $minute->lost_events,
                'containers' => $minute->containers,
                'new_conns' => $minute->new_conns,
                'distinct_dst_ips' => $minute->distinct_dst_ips,
                'distinct_dst_pairs' => $minute->distinct_dst_pairs,
                'distinct_dst_ports' => $minute->distinct_dst_ports,
                'off_web_pairs' => $minute->off_web_pairs,
                'distinct_capped' => $minute->distinct_capped,
            ], $minutes),
            context: ['top_dst_ports' => $newest->top_dst_ports],
        );
    }
}
