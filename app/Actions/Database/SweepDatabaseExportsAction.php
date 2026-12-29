<?php

declare(strict_types=1);

namespace App\Actions\Database;

use App\Data\Database\DatabaseExportSweepData;
use App\Enums\DatabaseExportDeletionReason;
use App\Enums\DatabaseExportStatus;
use App\Models\DatabaseExport;
use App\Services\Database\DatabaseExportDiscarder;
use App\Services\Database\DatabaseExportRules;
use App\Services\Database\DatabaseExportStorage;
use App\Support\Database\DatabaseAudit;
use Illuminate\Support\Facades\DB;

/**
 * Deletes export files whose time is up, straight on the object storage, so
 * it works while the node's agent is down. What counts is the bucket, not the
 * table: an object nobody has a live export for goes too. Runs whatever the
 * feature flag says. The agent and the bucket's own expiry rule are the two
 * layers behind this one.
 */
final class SweepDatabaseExportsAction
{
    public function __construct(
        private readonly DatabaseExportDiscarder $discarder,
        private readonly DatabaseExportStorage $storage,
    ) {}

    public function handle(): DatabaseExportSweepData
    {
        $expired = $this->endExpired();
        $deleted = DatabaseExportStorage::isConfigured() ? $this->emptyBucketOfStrays() : 0;

        $pruned = DatabaseExport::query()
            ->where('object_deleted_at', '<', now()->subDays(DatabaseExportRules::ROW_RETENTION_DAYS))
            ->delete();

        return new DatabaseExportSweepData($expired, $deleted, $pruned);
    }

    private function endExpired(): int
    {
        $ids = DatabaseExport::query()
            ->where('status', DatabaseExportStatus::Ready)
            ->where('expires_at', '<=', now())
            ->pluck('id');
        $ended = 0;

        foreach ($ids as $id) {
            $ended += DB::transaction(function () use ($id): int {
                $export = DatabaseExport::query()->whereKey($id)->lockForUpdate()->first();

                // Deleted or replaced meanwhile.
                if ($export === null || $export->status !== DatabaseExportStatus::Ready) {
                    return 0;
                }

                $this->discarder->discard(DatabaseAudit::EXPORT_SWEEP_ACTOR, $export, $export->database, DatabaseExportDeletionReason::Expired);

                return 1;
            });
        }

        return $ended;
    }

    /** The bucket is read before the table: an export's row always exists before its object can. */
    private function emptyBucketOfStrays(): int
    {
        $listedAt = now();
        $keys = $this->storage->keys();
        $live = DatabaseExport::query()
            ->whereIn('object_key', $keys)
            ->whereIn('status', [...DatabaseExportStatus::openCases(), DatabaseExportStatus::Ready])
            ->where('expires_at', '>', now())
            ->pluck('object_key')
            ->all();
        $strays = array_values(array_diff($keys, $live));

        foreach ($strays as $key) {
            $this->storage->delete($key);
        }

        // Whatever had ended by then has no object any more.
        DatabaseExport::query()
            ->whereIn('status', [DatabaseExportStatus::Failed, DatabaseExportStatus::Deleted])
            ->whereNull('object_deleted_at')
            ->where('updated_at', '<', $listedAt)
            ->update(['object_deleted_at' => now()]);

        return count($strays);
    }
}
