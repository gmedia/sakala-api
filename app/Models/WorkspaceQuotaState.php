<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\QuotaLevel;
use App\Enums\WorkspaceQuota;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One quota of a workspace as quotas:check last saw it, and what was told
 * about it. Goes with the workspace.
 *
 * @property int $id
 * @property string $workspace_id
 * @property WorkspaceQuota $quota
 * @property string $resource_id The bucket or Valkey store, or empty for a quota of the workspace itself.
 * @property int $used
 * @property int|null $quota_limit
 * @property QuotaLevel|null $level The highest level of this crossing; null once use fell below QuotaLevel::CLEAR_PERCENT.
 * @property QuotaLevel|null $notified_level
 * @property CarbonImmutable|null $notified_at
 * @property bool $email_pending
 * @property CarbonImmutable|null $emailed_at
 */
#[Fillable(['workspace_id', 'quota', 'resource_id', 'used', 'quota_limit', 'level', 'notified_level', 'notified_at', 'email_pending', 'emailed_at'])]
class WorkspaceQuotaState extends Model
{
    /** @var array<string, mixed> A quota not looked at yet: nothing used, nothing told. */
    protected $attributes = [
        'resource_id' => '',
        'used' => 0,
        'quota_limit' => null,
        'level' => null,
        'notified_level' => null,
        'notified_at' => null,
        'email_pending' => false,
        'emailed_at' => null,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quota' => WorkspaceQuota::class,
            'used' => 'integer',
            'quota_limit' => 'integer',
            'level' => QuotaLevel::class,
            'notified_level' => QuotaLevel::class,
            'notified_at' => 'immutable_datetime',
            'email_pending' => 'boolean',
            'emailed_at' => 'immutable_datetime',
        ];
    }
}
