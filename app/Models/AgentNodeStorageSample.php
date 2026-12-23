<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UsageStorageKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Databases or buckets of one node at one hourly snapshot: the sum of those
 * the API knows, next to the total the node reported.
 *
 * @property int $id
 * @property string $agent_node_id
 * @property UsageStorageKind $kind `database` or `bucket`.
 * @property CarbonImmutable $hour
 * @property int|null $attributed_bytes Null when a resource had no fresh reading.
 * @property int|null $reported_bytes Null when the node reported no total around the snapshot.
 */
#[Fillable(['agent_node_id', 'kind', 'hour', 'attributed_bytes', 'reported_bytes'])]
class AgentNodeStorageSample extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => UsageStorageKind::class,
            'hour' => 'immutable_datetime',
            'attributed_bytes' => 'integer',
            'reported_bytes' => 'integer',
        ];
    }
}
