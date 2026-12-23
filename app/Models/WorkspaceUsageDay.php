<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * What one workspace used on one WIB day: the sum of its ProjectUsageDay rows
 * and its storage samples (docs/USAGE_METERING.md).
 *
 * @property int $id
 * @property string $workspace_id
 * @property string $day `YYYY-MM-DD`, WIB.
 * @property int $web_container_minutes
 * @property int $worker_container_minutes
 * @property int $job_seconds
 * @property int $build_seconds
 * @property int $memory_mb_minutes
 * @property float $cpu_core_minutes
 * @property float|null $coverage_ratio The lowest of its projects; null when none has one.
 * @property int $database_bytes_max
 * @property int $database_byte_hours
 * @property int $bucket_bytes_max
 * @property int $bucket_byte_hours
 * @property int $valkey_used_bytes_max
 * @property int $valkey_reserved_byte_hours
 * @property float $storage_coverage_ratio Share of the 24 hourly snapshots that exist and are complete for the workspace.
 * @property CarbonImmutable $computed_at
 */
#[Fillable([
    'workspace_id',
    'day',
    'web_container_minutes',
    'worker_container_minutes',
    'job_seconds',
    'build_seconds',
    'memory_mb_minutes',
    'cpu_core_minutes',
    'coverage_ratio',
    'database_bytes_max',
    'database_byte_hours',
    'bucket_bytes_max',
    'bucket_byte_hours',
    'valkey_used_bytes_max',
    'valkey_reserved_byte_hours',
    'storage_coverage_ratio',
    'computed_at',
])]
class WorkspaceUsageDay extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'web_container_minutes' => 'integer',
            'worker_container_minutes' => 'integer',
            'job_seconds' => 'integer',
            'build_seconds' => 'integer',
            'memory_mb_minutes' => 'integer',
            'cpu_core_minutes' => 'float',
            'coverage_ratio' => 'float',
            'database_bytes_max' => 'integer',
            'database_byte_hours' => 'integer',
            'bucket_bytes_max' => 'integer',
            'bucket_byte_hours' => 'integer',
            'valkey_used_bytes_max' => 'integer',
            'valkey_reserved_byte_hours' => 'integer',
            'storage_coverage_ratio' => 'float',
            'computed_at' => 'immutable_datetime',
        ];
    }
}
