<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Database;

use App\Enums\DatabaseExportDeletionReason;
use App\Enums\DatabaseExportStatus;
use App\Models\DatabaseExport;
use App\Models\User;
use App\Support\Database\DatabaseExportFailure;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One export of a database. Never holds the file's name in the bucket or a
 * link: a link only comes from its own endpoint.
 *
 * @mixin DatabaseExport
 *
 * @property DatabaseExport $resource
 */
final class DatabaseExportResource extends JsonResource
{
    /** Relations every response of this resource needs. */
    public const RELATIONS = ['requester:id,name', 'linkTaker:id,name'];

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $export = $this->resource;
        // Past its lifetime the file is gone for everyone, a moment before the sweep deletes it.
        $expired = $export->status === DatabaseExportStatus::Ready && ! $export->isDownloadable();
        $status = $expired ? DatabaseExportStatus::Deleted : $export->status;
        $deletion = $expired ? DatabaseExportDeletionReason::Expired : $export->deletion_reason;

        return [
            'id' => $export->id,
            /**
             * `queued` until the database's node takes it, at most an hour; `running` while the node dumps and uploads;
             * `ready` once an owner can take a link; `failed`, see `failure`; `deleted`, see `deletion`.
             */
            'status' => $status,
            /** Size of the file, in bytes; `null` until it is ready. */
            'size_bytes' => $export->size_bytes,
            /** SHA-256 of the whole file, 64 lowercase hexadecimal characters; `null` until it is ready. */
            'sha256' => $export->sha256,
            /** Who asked for it; `null` once that account is deleted. */
            'requested_by' => self::person($export->requester),
            'created_at' => $export->created_at->toAtomString(),
            /** When the node started on it. */
            'started_at' => $export->started_at?->toAtomString(),
            'ready_at' => $export->ready_at?->toAtomString(),
            /** When the file is deleted, set from the start. */
            'expires_at' => $export->expires_at->toAtomString(),
            /**
             * The newest download link that was handed out; `null` when none was. Whether the download finished is not
             * known. `by` is `null` once that account is deleted.
             *
             * @var array{at: string, by: array{id: int, name: string}|null}|null
             */
            'last_link' => $export->last_link_at === null ? null : [
                'at' => $export->last_link_at->toAtomString(),
                'by' => self::person($export->linkTaker),
            ],
            /**
             * Only while `status` is `failed`: `code` from the agent or the API, and `message` in Indonesian.
             *
             * @var array{code: string, message: string}|null
             */
            'failure' => $status === DatabaseExportStatus::Failed ? [
                'code' => (string) $export->error_code,
                'message' => DatabaseExportFailure::message($export->error_code),
            ] : null,
            /**
             * Only while `status` is `deleted`: `reason` is `expired`, `requested`, `replaced`, `database_deleted`,
             * `database_moved`, or `operator`, and `message` in Indonesian.
             *
             * @var array{reason: string, message: string}|null
             */
            'deletion' => $status === DatabaseExportStatus::Deleted && $deletion !== null ? [
                'reason' => $deletion->value,
                'message' => DatabaseExportFailure::deletionMessage($deletion),
            ] : null,
        ];
    }

    /** @return array{id: int, name: string}|null */
    private static function person(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => $user->name];
    }
}
