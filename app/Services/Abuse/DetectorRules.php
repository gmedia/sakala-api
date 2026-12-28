<?php

declare(strict_types=1);

namespace App\Services\Abuse;

/**
 * The flags, thresholds, and fixed rules of the abuse detectors
 * (docs/ABUSE.md, "Detektor"). All of them need abuse reports on as well:
 * without the queue there is nowhere to put a finding.
 */
final class DetectorRules
{
    /** `actor_id` in the audit trail of a suspension made from outbound connections. */
    public const EGRESS_ACTOR_ID = 'abuse:egress';

    /** Days a minute of outbound connection counts is kept (`abuse:prune`). The privacy notice names it, so it is not a setting. */
    public const EGRESS_RETENTION_DAYS = 14;

    /**
     * Days an admin's "this is fine" holds: a dismissed finding is not
     * reported again unless it gets worse, and a project whose
     * suspension was lifted is reported but not suspended automatically.
     */
    public const DECISION_HOLDS_DAYS = 7;

    public const DEFAULT_SUSPECT_PAIRS = 200;

    public const DEFAULT_SUSPECT_IPS = 100;

    public const DEFAULT_SEVERE_OFF_WEB_PAIRS = 300;

    public const DEFAULT_FANOUT_IPS = 50;

    public const DEFAULT_CPU_PERCENT = 85;

    public const DEFAULT_CPU_MINUTES = 55;

    /** Suspect minutes, within the last SUSPECT_WINDOW_MINUTES, that make a finding. */
    public const SUSPECT_MINUTES = 2;

    public const SUSPECT_WINDOW_MINUTES = 5;

    /** Severe minutes in a row, one missing minute allowed, that make a severe finding. */
    public const SEVERE_MINUTES = 3;

    /** Fan-out minutes, within the last FANOUT_WINDOW_MINUTES, that make a finding: one in ten may be missing. */
    public const FANOUT_MINUTES = 27;

    public const FANOUT_WINDOW_MINUTES = 30;

    /** A minute watched for less than this, or with lost events, is no proof that a project was quiet. */
    public const COMPLETE_MINUTE_SECONDS = 45;

    /** Minutes `abuse:detect-cpu` looks back. */
    public const CPU_WINDOW_MINUTES = 60;

    public static function egressEnabled(): bool
    {
        return AbuseReportRules::enabled() && config('sakala.abuse_detectors.egress.enabled') === true;
    }

    public static function egressSuspends(): bool
    {
        return self::egressEnabled() && config('sakala.abuse_detectors.egress.auto_suspend') === true;
    }

    public static function cpuEnabled(): bool
    {
        return AbuseReportRules::enabled() && config('sakala.abuse_detectors.cpu.enabled') === true;
    }

    /** Different address and port pairs in a minute that make it suspect. */
    public static function suspectPairs(): int
    {
        return self::positive('egress.suspect_pairs', self::DEFAULT_SUSPECT_PAIRS);
    }

    /** Different addresses in a minute that make it suspect. */
    public static function suspectIps(): int
    {
        return self::positive('egress.suspect_ips', self::DEFAULT_SUSPECT_IPS);
    }

    /** Different pairs outside the web and DNS ports in a minute that make it severe. */
    public static function severeOffWebPairs(): int
    {
        return self::positive('egress.severe_off_web_pairs', self::DEFAULT_SEVERE_OFF_WEB_PAIRS);
    }

    /** Different addresses in a minute that count as fan-out. */
    public static function fanoutIps(): int
    {
        return self::positive('egress.fanout_ips', self::DEFAULT_FANOUT_IPS);
    }

    /** Percent of a container's CPU limit from which a minute counts as busy. */
    public static function cpuPercent(): int
    {
        return min(100, self::positive('cpu.percent', self::DEFAULT_CPU_PERCENT));
    }

    /** Busy minutes in the last CPU_WINDOW_MINUTES that make a finding. */
    public static function cpuMinutes(): int
    {
        return min(self::CPU_WINDOW_MINUTES, self::positive('cpu.minutes', self::DEFAULT_CPU_MINUTES));
    }

    /** An empty or senseless value falls back to the default rather than flagging everyone. */
    private static function positive(string $key, int $default): int
    {
        $value = filter_var(config("sakala.abuse_detectors.{$key}"), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $value === false ? $default : $value;
    }
}
