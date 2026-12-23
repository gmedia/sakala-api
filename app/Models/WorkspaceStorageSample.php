<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UsageStorageKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * What a workspace stored of one kind at one hourly snapshot. Only workspaces
 * that own such a resource get a row; `usage_storage_snapshots` says which
 * hours were looked at.
 *
 * @property int $id
 * @property string $workspace_id The owner at the snapshot.
 * @property UsageStorageKind $kind
 * @property CarbonImmutable $hour
 * @property int|null $bytes Null when one of the resources had no fresh reading: unknown, not zero.
 */
#[Fillable(['workspace_id', 'kind', 'hour', 'bytes'])]
class WorkspaceStorageSample extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => UsageStorageKind::class,
            'hour' => 'immutable_datetime',
            'bytes' => 'integer',
        ];
    }
}
