<?php

declare(strict_types=1);

namespace App\Enums;

use App\Services\Uptime\UptimePolicy;

/**
 * Why one uptime check failed, as the agent classifies it with the readiness
 * rule (heartbeat `metadata.workloads.probes[].failure`).
 */
enum UptimeFailureReason: string
{
    /** The app answered with a status of 500 or more. */
    case Http5xx = 'http_5xx';
    case NoConnection = 'no_connection';
    /** No answer within the probe's read timeout (UptimePolicy::PROBE_TIMEOUT_SECONDS). */
    case Timeout = 'timeout';
    /** The app's container was not found from the router. */
    case Unresolved = 'unresolved';

    /** The reason as the down email says it, after "gagal:". */
    public function sentence(?int $statusCode): string
    {
        return match ($this) {
            self::Http5xx => $statusCode === null
                ? 'aplikasi menjawab dengan error'
                : "aplikasi menjawab dengan error {$statusCode}",
            self::NoConnection => 'aplikasi tidak menerima koneksi',
            self::Timeout => 'aplikasi tidak menjawab dalam '.UptimePolicy::PROBE_TIMEOUT_SECONDS.' detik',
            self::Unresolved => 'container aplikasi tidak ditemukan',
        };
    }
}
