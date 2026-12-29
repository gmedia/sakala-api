<?php

declare(strict_types=1);

namespace App\Jobs\Database;

use App\Enums\DatabaseExportStatus;
use App\Models\DatabaseExport;
use App\Services\Database\DatabaseExportStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Deletes the object of an export that ended, right after the transaction
 * that ended it, so nobody's request waits for the object storage. Tried
 * once: `database-exports:sweep` deletes what this could not.
 */
final class DeleteDatabaseExportObjectJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $exportId,
    ) {}

    public function handle(DatabaseExportStorage $storage): void
    {
        $export = DatabaseExport::query()->find($this->exportId);

        if ($export === null
            || ! in_array($export->status, [DatabaseExportStatus::Failed, DatabaseExportStatus::Deleted], true)
            || ! DatabaseExportStorage::isConfigured()) {
            return;
        }

        try {
            $storage->delete($export->object_key);
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        $export->update(['object_deleted_at' => now()]);
    }
}
