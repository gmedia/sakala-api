<?php

declare(strict_types=1);

namespace App\Enums;

/** Which rule of a detector a project met (docs/ABUSE.md). */
enum AbuseDetectorRule: string
{
    /** Many different destinations in several minutes; a busy crawler does this too. */
    case ScanSuspect = 'scan_suspect';

    /** Hundreds of destinations per minute outside the web ports, minutes on end. */
    case ScanSevere = 'scan_severe';

    /** Many different addresses for half an hour, as a proxy for others would. */
    case FanoutSustained = 'fanout_sustained';

    /** A container at its CPU limit for an hour, as a miner would be. */
    case CpuSustained = 'cpu_sustained';

    public function source(): AbuseReportSource
    {
        return $this === self::CpuSustained ? AbuseReportSource::DetectorCpu : AbuseReportSource::DetectorEgress;
    }

    public function category(): AbuseReportCategory
    {
        return match ($this) {
            self::ScanSuspect, self::ScanSevere => AbuseReportCategory::Scanning,
            self::FanoutSustained => AbuseReportCategory::Proxy,
            self::CpuSustained => AbuseReportCategory::Mining,
        };
    }

    /**
     * The numbers of a minute whose highest value the evidence keeps (`peak`).
     *
     * @return list<string>
     */
    public function measures(): array
    {
        return $this === self::CpuSustained
            ? ['cpu_percent_of_limit']
            : ['new_conns', 'distinct_dst_ips', 'distinct_dst_pairs', 'distinct_dst_ports', 'off_web_pairs'];
    }

    /** Whether each finding adds minutes to the evidence. A CPU finding brings its whole hour, of one container. */
    public function mergesMinutes(): bool
    {
        return $this !== self::CpuSustained;
    }
}
