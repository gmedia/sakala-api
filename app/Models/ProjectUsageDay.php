<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * What one project used on one WIB day (docs/USAGE_METERING.md). The project
 * may be gone: `project_id` then points at nothing, and no name is kept.
 *
 * @property int $id
 * @property string $project_id
 * @property string $workspace_id The owner at the end of the day.
 * @property string $day `YYYY-MM-DD`, WIB.
 * @property int $web_container_minutes
 * @property int $worker_container_minutes
 * @property int $job_seconds
 * @property int $build_seconds
 * @property int $memory_mb_minutes Container minutes times the memory limit in MB; a container without a limit adds nothing.
 * @property float $cpu_core_minutes
 * @property float|null $coverage_ratio Share of the day (0 to 1) in which the project's nodes were seen, the lowest of them. Null when no container ran or should have run.
 * @property CarbonImmutable $computed_at
 */
#[Fillable([
    'project_id',
    'workspace_id',
    'day',
    'web_container_minutes',
    'worker_container_minutes',
    'job_seconds',
    'build_seconds',
    'memory_mb_minutes',
    'cpu_core_minutes',
    'coverage_ratio',
    'computed_at',
])]
class ProjectUsageDay extends Model
{
    public const UNIQUE_BY = ['project_id', 'day'];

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
            'computed_at' => 'immutable_datetime',
        ];
    }
}
