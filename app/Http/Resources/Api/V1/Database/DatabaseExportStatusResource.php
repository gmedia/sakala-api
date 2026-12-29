<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Database;

use App\Data\Database\DatabaseExportStatusData;
use App\Services\Database\DatabaseExportRules;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DatabaseExportStatusData
 *
 * @property DatabaseExportStatusData $resource
 */
final class DatabaseExportStatusResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $status = $this->resource;
        $refusal = $status->refusal;

        return [
            /** The newest export of this database, also a failed or deleted one; `null` when there never was one, or it ended more than 30 days ago. */
            'export' => $status->export === null ? null : new DatabaseExportResource($status->export),
            /** Whether this account may ask for exports and take links: owners of the workspace only, not an admin who is not one. */
            'can_request' => $status->canRequest,
            /** Whether this account may stop or delete `export`: owners and admins. */
            'can_delete' => $status->canDelete,
            /**
             * Why `POST` would be refused now; `null` when it would be accepted. The same `code` and `message` as that
             * refusal. `retry_at` is set for `DATABASE_EXPORT_LIMIT_REACHED`, `DATABASE_EXPORT_CREDENTIALS_NEW`,
             * and `DATABASE_EXPORT_OWNER_NEW` only; the last two are about the account that asks, and the rest
             * apply to every owner.
             *
             * @var array{code: string, message: string, retry_at: string|null}|null
             */
            'refusal' => $refusal === null ? null : [
                'code' => $refusal::CODE,
                'message' => $refusal->getMessage(),
                'retry_at' => $refusal->context()['retry_at'] ?? null,
            ],
            /**
             * What an export may take: the largest database and file in bytes, exports per 24 hours of this database and
             * of the whole workspace, and how long a file is kept.
             *
             * @var array{max_database_bytes: int, max_file_bytes: int, max_per_database: int, max_per_workspace: int, lifetime_hours: int}
             */
            'limits' => [
                'max_database_bytes' => DatabaseExportRules::maxDatabaseBytes(),
                'max_file_bytes' => DatabaseExportRules::maxFileBytes(),
                'max_per_database' => DatabaseExportRules::maxPerDatabase(),
                'max_per_workspace' => DatabaseExportRules::maxPerWorkspace(),
                'lifetime_hours' => DatabaseExportRules::lifetimeHours(),
            ],
        ];
    }
}
