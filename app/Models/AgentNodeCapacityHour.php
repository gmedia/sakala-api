<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * What one node reported over one hour, for usage metering: how long it was in
 * contact, how many containers it ran, and in how many minutes it sampled them.
 *
 * @property int $id
 * @property string $agent_node_id
 * @property CarbonImmutable $hour Start of the hour, UTC.
 * @property int $heartbeat_count
 * @property int $covered_seconds Seconds between two heartbeats no further apart than the offline limit, with a known container count.
 * @property int $active_workload_seconds Containers the node ran (`metadata.workloads.active`: web, workers, release and job containers) times those seconds.
 * @property int $sampled_minutes Minutes with a metrics sample, 0 to 60; an empty sample counts, it says nothing ran.
 * @property CarbonImmutable|null $last_sampled_minute
 * @property int|null $database_bytes Latest total of the databases the node listed.
 * @property int|null $bucket_bytes Latest total of the buckets the node listed.
 * @property CarbonImmutable|null $metrics_rolled_up_at When the finished hour reached `project_metric_hours`; null means its samples are not there.
 */
#[Fillable([
    'agent_node_id',
    'hour',
    'heartbeat_count',
    'covered_seconds',
    'active_workload_seconds',
    'sampled_minutes',
    'last_sampled_minute',
    'database_bytes',
    'bucket_bytes',
    'metrics_rolled_up_at',
])]
class AgentNodeCapacityHour extends Model
{
    public const UNIQUE_BY = ['agent_node_id', 'hour'];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hour' => 'immutable_datetime',
            'heartbeat_count' => 'integer',
            'covered_seconds' => 'integer',
            'active_workload_seconds' => 'integer',
            'sampled_minutes' => 'integer',
            'last_sampled_minute' => 'immutable_datetime',
            'database_bytes' => 'integer',
            'bucket_bytes' => 'integer',
            'metrics_rolled_up_at' => 'immutable_datetime',
        ];
    }
}
