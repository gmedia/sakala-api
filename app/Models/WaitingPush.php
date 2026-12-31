<?php

declare(strict_types=1);

namespace App\Models;

use App\Data\GitHub\PushData;
use App\Enums\WaitingPushReason;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The latest push of a project that could not deploy because of a limit that
 * passes by itself. At most one per project (unique `project_id`): a newer
 * push replaces it in place. Written and deleted only through WaitingPushes,
 * under the project row lock.
 *
 * @property string $id
 * @property string $project_id
 * @property string $workspace_id The project's workspace when the push arrived.
 * @property string $delivery_id X-GitHub-Delivery of the push that waits now.
 * @property string $branch
 * @property string $commit_sha
 * @property string|null $commit_message
 * @property string|null $pusher_name
 * @property string|null $before_sha The payload's `before`, to order pushes of the same second.
 * @property CarbonImmutable|null $pushed_at When GitHub received the push.
 * @property WaitingPushReason $waiting_for
 * @property CarbonImmutable $waiting_since When the project began to wait: its place in the queue, kept when a newer push replaces this one.
 * @property CarbonImmutable $received_at When this push arrived; it waits MAX_WAIT_HOURS from here.
 * @property CarbonImmutable|null $not_before Not tried again before this time.
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'project_id',
    'workspace_id',
    'delivery_id',
    'branch',
    'commit_sha',
    'commit_message',
    'pusher_name',
    'before_sha',
    'pushed_at',
    'waiting_for',
    'waiting_since',
    'received_at',
    'not_before',
])]
final class WaitingPush extends Model
{
    use HasUuids;

    /**
     * How long a push may wait. A build slot frees within an hour and a
     * deployment ends within minutes, so only a long outage gets here, and
     * a deployment that starts a day later would surprise more than help.
     */
    public const MAX_WAIT_HOURS = 24;

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function expiresAt(): CarbonImmutable
    {
        return $this->received_at->addHours(self::MAX_WAIT_HOURS);
    }

    public function toPushData(): PushData
    {
        return new PushData(
            deliveryId: $this->delivery_id,
            branch: $this->branch,
            commitSha: $this->commit_sha,
            commitMessage: $this->commit_message,
            pusherName: $this->pusher_name,
            beforeSha: $this->before_sha,
            pushedAt: $this->pushed_at,
        );
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'waiting_for' => WaitingPushReason::class,
            'pushed_at' => 'immutable_datetime',
            'waiting_since' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'not_before' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
