<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * New outbound connections of one project in one minute, summed over its
 * containers on one node. Only minutes in which a container reached the node's
 * report floor exist, so a missing one means few connections or no report.
 * Every count is a lower bound. Holds no address.
 *
 * @property int $id
 * @property string $project_id
 * @property string $agent_node_id
 * @property CarbonImmutable $ended_at
 * @property int $observed_seconds
 * @property int|null $lost_events Events of the whole node lost in the minute; null when unknown.
 * @property int $containers
 * @property int $new_conns
 * @property int $distinct_dst_ips Summed per container, so replicas that reach the same address count it each.
 * @property int $distinct_dst_pairs
 * @property int $distinct_dst_ports
 * @property int $off_web_pairs At least this many address and port pairs of one container, the one with the most, were on neither a web nor the DNS port (EgressCountsData).
 * @property bool $distinct_capped
 * @property list<array{protocol: string, port: int, new_conns: int}> $top_dst_ports
 */
#[Fillable([
    'project_id',
    'agent_node_id',
    'ended_at',
    'observed_seconds',
    'lost_events',
    'containers',
    'new_conns',
    'distinct_dst_ips',
    'distinct_dst_pairs',
    'distinct_dst_ports',
    'off_web_pairs',
    'distinct_capped',
    'top_dst_ports',
])]
class WorkloadEgressMinute extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'ended_at' => 'immutable_datetime',
            'observed_seconds' => 'integer',
            'lost_events' => 'integer',
            'containers' => 'integer',
            'new_conns' => 'integer',
            'distinct_dst_ips' => 'integer',
            'distinct_dst_pairs' => 'integer',
            'distinct_dst_ports' => 'integer',
            'off_web_pairs' => 'integer',
            'distinct_capped' => 'boolean',
            'top_dst_ports' => 'array',
        ];
    }
}
