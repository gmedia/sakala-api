<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DatabaseExportDeletionReason;
use App\Enums\DatabaseExportStatus;
use Carbon\CarbonImmutable;
use Database\Factories\DatabaseExportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One `pg_dump` file of a managed database that an owner asked for
 * (docs/DATABASE.md, "Ekspor isi database"). Who may use it is always decided
 * by the database's workspace now, not by the one stored here.
 *
 * @property string $id
 * @property string|null $database_id
 * @property string|null $workspace_id The workspace the file counts for.
 * @property int|null $requested_by
 * @property string|null $agent_command_id
 * @property DatabaseExportStatus $status
 * @property string $object_key Name in the export bucket (DatabaseExportStorage::KEY_PATTERN); never shown.
 * @property int|null $size_bytes
 * @property string|null $sha256 Of the whole file, lowercase hexadecimal.
 * @property string|null $error_code Set while `failed`; DatabaseExportFailure explains it.
 * @property DatabaseExportDeletionReason|null $deletion_reason Set while `deleted`.
 * @property CarbonImmutable|null $started_at When its dump may have started; null when the node said it never ran.
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $first_link_at
 * @property CarbonImmutable|null $last_link_at
 * @property int|null $last_link_by
 * @property CarbonImmutable|null $object_deleted_at When the bucket confirmed the object is gone.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Fillable([
    'database_id',
    'workspace_id',
    'requested_by',
    'agent_command_id',
    'status',
    'object_key',
    'size_bytes',
    'sha256',
    'error_code',
    'deletion_reason',
    'started_at',
    'ready_at',
    'expires_at',
    'first_link_at',
    'last_link_at',
    'last_link_by',
    'object_deleted_at',
])]
#[Hidden(['object_key'])]
class DatabaseExport extends Model
{
    /** @use HasFactory<DatabaseExportFactory> */
    use HasFactory, HasUuids;

    /** @return BelongsTo<ManagedDatabase, $this> */
    public function database(): BelongsTo
    {
        return $this->belongsTo(ManagedDatabase::class, 'database_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function linkTaker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_link_by');
    }

    /** Whether a download link may be made for it now. */
    public function isDownloadable(): bool
    {
        return $this->status === DatabaseExportStatus::Ready && $this->expires_at->isFuture();
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', DatabaseExportStatus::openCases());
    }

    /**
     * Exports since `$since` that count towards the limits: waiting, running,
     * or whose dump ran, whatever came of it.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAttemptedSince(Builder $query, CarbonImmutable $since): Builder
    {
        return $query
            ->where('created_at', '>', $since)
            ->where(fn (Builder $attempted): Builder => $attempted
                ->whereIn('status', DatabaseExportStatus::openCases())
                ->orWhereNotNull('started_at'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => DatabaseExportStatus::class,
            'deletion_reason' => DatabaseExportDeletionReason::class,
            'size_bytes' => 'integer',
            'started_at' => 'immutable_datetime',
            'ready_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'first_link_at' => 'immutable_datetime',
            'last_link_at' => 'immutable_datetime',
            'object_deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
