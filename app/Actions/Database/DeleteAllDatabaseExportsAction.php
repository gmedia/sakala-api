<?php

declare(strict_types=1);

namespace App\Actions\Database;

use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\DatabaseExportDeletionReason;
use App\Enums\DatabaseExportStatus;
use App\Models\AgentCommand;
use App\Models\DatabaseExport;
use App\Services\Database\DatabaseExportDiscarder;
use App\Services\Database\DatabaseExportStorage;
use App\Support\Database\DatabaseAudit;
use Illuminate\Support\Facades\DB;

/**
 * Before an API without ExportDatabase takes over: ends every export, empties
 * the bucket, and deletes the ExportDatabase commands, whose type an older
 * API fails to read. A command a node still runs is asked to stop and kept,
 * because its node has to report on it; the caller runs this again.
 */
final class DeleteAllDatabaseExportsAction
{
    public function __construct(
        private readonly DatabaseExportDiscarder $discarder,
        private readonly DatabaseExportStorage $storage,
    ) {}

    /** @return int Commands a node still runs. */
    public function handle(): int
    {
        DatabaseExport::query()
            ->whereIn('status', [...DatabaseExportStatus::openCases(), DatabaseExportStatus::Ready])
            ->pluck('id')
            ->each(fn (string $id) => $this->end($id));

        if (DatabaseExportStorage::isConfigured()) {
            foreach ($this->storage->keys() as $key) {
                $this->storage->delete($key);
            }
        }

        AgentCommand::query()
            ->where('type', AgentCommandType::ExportDatabase)
            ->whereNotIn('status', AgentCommandStatus::openCases())
            ->delete();

        return AgentCommand::query()->where('type', AgentCommandType::ExportDatabase)->count();
    }

    private function end(string $exportId): void
    {
        DB::transaction(function () use ($exportId): void {
            /** @var string|null $databaseId */
            $databaseId = DatabaseExport::query()->whereKey($exportId)->value('database_id');

            if ($databaseId !== null) {
                $this->discarder->lockCommands($databaseId);
            }

            $export = DatabaseExport::query()->whereKey($exportId)->lockForUpdate()->first();

            if ($export !== null && ($export->status->isOpen() || $export->status === DatabaseExportStatus::Ready)) {
                $this->discarder->discard(DatabaseAudit::EXPORT_DELETE_ALL_ACTOR, $export, $export->database, DatabaseExportDeletionReason::Operator);
            }
        });
    }
}
