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
 * @property bool $app_pending The crossing is still to be told in the app.
 * @property QuotaLevel|null $notified_level What was last told there, under this limit.
 * @property CarbonImmutable|null $notified_at
 * @property bool $email_pending The crossing is still to be emailed.
 * @property QuotaLevel|null $emailed_level What was last emailed, under this limit.
 * @property CarbonImmutable|null $emailed_at The last email, whatever the limit was then.
 */
#[Fillable(['workspace_id', 'quota', 'resource_id', 'used', 'quota_limit', 'level', 'app_pending', 'notified_level', 'notified_at', 'email_pending', 'emailed_level', 'emailed_at'])]
class WorkspaceQuotaState extends Model
{
    /** @var array<string, mixed> A quota not looked at yet: nothing used, nothing told. */
    protected $attributes = [
        'resource_id' => '',
        'used' => 0,
        'quota_limit' => null,
        'level' => null,
        'app_pending' => false,
        'notified_level' => null,
        'notified_at' => null,
        'email_pending' => false,
        'emailed_level' => null,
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
            'app_pending' => 'boolean',
            'notified_level' => QuotaLevel::class,
            'notified_at' => 'immutable_datetime',
            'email_pending' => 'boolean',
            'emailed_level' => QuotaLevel::class,
            'emailed_at' => 'immutable_datetime',
        ];
    }
}
