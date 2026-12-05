<?php

declare(strict_types=1);

namespace App\Services\Uptime;

/**
 * The fixed rules and the configurable thresholds of uptime alerts. The
 * agent probes each running app through the router container with the
 * readiness rule (a status below 500 is up) and reports the results in its
 * heartbeat; RecordWorkloadProbesAction runs the state machine with these
 * numbers, and uptime:sweep and uptime:prune keep the tables tidy.
 */
final class UptimePolicy
{
    /** Failed checks in a row before an app counts as down. */
    public const DEFAULT_FAILURES_BEFORE_ALERT = 3;

    /** Answered checks in a row before a down app counts as up again. */
    public const DEFAULT_SUCCESSES_BEFORE_RECOVERY = 2;

    /** Days an ended incident is kept. */
    public const DEFAULT_INCIDENT_RETENTION_DAYS = 30;

    /** Seconds without a check before a project is no longer monitored. */
    public const DEFAULT_STALE_AFTER_SECONDS = 300;

    /** The longest probe interval the agent accepts (`SAKALA_WORKLOAD_PROBE_INTERVAL_SECONDS`). */
    public const AGENT_MAX_PROBE_INTERVAL_SECONDS = 120;

    /**
     * The stale limit must cover at least this many probe intervals, so one
     * late or skipped round does not stop monitoring.
     */
    public const STALE_INTERVALS = 2.5;

    /**
     * The lowest stale limit honoured: STALE_INTERVALS × AGENT_MAX_PROBE_INTERVAL_SECONDS.
     * A smaller SAKALA_UPTIME_STALE_AFTER_SECONDS is raised to this.
     */
    public const MIN_STALE_AFTER_SECONDS = 300;

    /** The capability a node advertises when it sends `metadata.workloads.probes`. */
    public const CAPABILITY = 'workload-probes';

    /** User-Agent of the agent's probe request; the runtime log search hides lines that contain it. */
    public const PROBE_USER_AGENT = 'sakala-uptime';

    /** The probe's read timeout on the agent, which the down email names. */
    public const PROBE_TIMEOUT_SECONDS = 5;

    /** Probes one heartbeat may carry; one per web deployment the node serves. */
    public const MAX_PROBE_ITEMS = 200;

    /** Lowest and highest HTTP status a probe may report. */
    public const MIN_STATUS_CODE = 100;

    public const MAX_STATUS_CODE = 599;

    /** A round with at least this many probes is checked by the platform guard. */
    public const PLATFORM_GUARD_MIN_PROBES = 4;

    /**
     * Down probes per probe in a round at or above which the round says more
     * about the node or its router than about the apps: it is ignored.
     */
    public const PLATFORM_GUARD_DOWN_SHARE = 0.5;

    /** In the steady state `last_checked_at` is written at most this often, in seconds. */
    public const STEADY_WRITE_SECONDS = 300;

    /** Days of incidents the uptime endpoint lists and sums into `downtime_seconds_7d`. */
    public const INCIDENT_WINDOW_DAYS = 7;

    /** Incidents the uptime endpoint lists at most, newest first. */
    public const MAX_LISTED_INCIDENTS = 20;

    /** The "Lihat log" link of the down email opens the log this many minutes before the first failed check. */
    public const LOG_LINK_LEAD_MINUTES = 5;

    /** Highest value the smallint counters hold; a longer streak stops counting there. */
    public const MAX_COUNTER = 32767;

    /**
     * Config key of the runtime log search flag, which decides whether the
     * down email links to the log search. Read by key so this works whether
     * or not that feature is installed: absent means off.
     */
    private const RUNTIME_LOG_SEARCH_FLAG = 'sakala.runtime_log_search.enabled';

    public static function enabled(): bool
    {
        return config('sakala.uptime.enabled') === true;
    }

    public static function runtimeLogSearchEnabled(): bool
    {
        return config(self::RUNTIME_LOG_SEARCH_FLAG) === true;
    }

    public function failuresBeforeAlert(): int
    {
        return self::positiveOr('sakala.uptime.failures_before_alert', self::DEFAULT_FAILURES_BEFORE_ALERT);
    }

    public function successesBeforeRecovery(): int
    {
        return self::positiveOr('sakala.uptime.successes_before_recovery', self::DEFAULT_SUCCESSES_BEFORE_RECOVERY);
    }

    public function incidentRetentionDays(): int
    {
        return self::positiveOr('sakala.uptime.incident_retention_days', self::DEFAULT_INCIDENT_RETENTION_DAYS);
    }

    /** At least MIN_STALE_AFTER_SECONDS, whatever is configured. */
    public function staleAfterSeconds(): int
    {
        return max(self::MIN_STALE_AFTER_SECONDS, self::positiveOr('sakala.uptime.stale_after_seconds', self::DEFAULT_STALE_AFTER_SECONDS));
    }

    /**
     * Whether a round of probes is inconclusive: at least
     * PLATFORM_GUARD_MIN_PROBES, and at least half of them down.
     */
    public function isPlatformFailure(int $probes, int $down): bool
    {
        return $probes >= self::PLATFORM_GUARD_MIN_PROBES
            && $down >= $probes * self::PLATFORM_GUARD_DOWN_SHARE;
    }

    private static function positiveOr(string $key, int $default): int
    {
        $value = config($key);

        return max(1, filled($value) ? (int) $value : $default);
    }
}
