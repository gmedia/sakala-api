<?php

declare(strict_types=1);

namespace App\Actions\Database;

use App\Enums\DatabaseExportDeletionReason;
use App\Enums\DatabaseExportStatus;
use App\Models\DatabaseExport;
use App\Models\User;
use App\Services\Database\DatabaseExportDiscarder;
use Illuminate\Support\Facades\DB;

/** Stops an export, or deletes its file early. One that already ended is left as it is. */
final class DeleteDatabaseExportAction
{
    public function __construct(
        private readonly DatabaseExportDiscarder $discarder,
    ) {}

    public function handle(User $actor, DatabaseExport $export): DatabaseExport
    {
        return DB::transaction(function () use ($actor, $export): DatabaseExport {
            if ($export->database_id !== null) {
                $this->discarder->lockCommands($export->database_id);
            }

            /** @var DatabaseExport $locked */
            $locked = DatabaseExport::query()->whereKey($export->id)->lockForUpdate()->firstOrFail();

            if ($locked->status->isOpen() || $locked->status === DatabaseExportStatus::Ready) {
                $this->discarder->discard($actor, $locked, $locked->database, DatabaseExportDeletionReason::Requested);
            }

            return $locked;
        });
    }
}
