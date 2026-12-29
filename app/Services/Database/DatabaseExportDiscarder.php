<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\DatabaseExportDeletionReason;
use App\Enums\DatabaseExportStatus;
use App\Jobs\Database\DeleteDatabaseExportObjectJob;
use App\Models\AgentCommand;
use App\Models\DatabaseExport;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Support\Database\DatabaseAudit;

/**
 * Ends exports before their time: stops one that waits or runs, and deletes
 * the file of one that is ready. The caller holds a transaction.
 *
 * Lock order: a node's report locks the command, then the database, then the
 * export. A path that ends exports of a database it is about to lock
 * therefore calls lockCommands() first.
 */
final class DatabaseExportDiscarder
{
    /** `error_code` of an ExportDatabase closed before a node claimed it. */
    public const string CANCELLED_BEFORE_CLAIM = 'database_export_cancelled';

    public function __construct(
        private readonly DatabaseCommandService $commands,
    ) {}

    public function lockCommands(string $databaseId): void
    {
        AgentCommand::query()
            ->where('database_id', $databaseId)
            ->where('type', AgentCommandType::ExportDatabase)
            ->open()
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /** Every export of the database that still runs or has a file. */
    public function discardAllOf(User|string $actor, ManagedDatabase $database, DatabaseExportDeletionReason $reason): void
    {
        $database->exports()
            ->whereIn('status', [...DatabaseExportStatus::openCases(), DatabaseExportStatus::Ready])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(fn (DatabaseExport $export) => $this->discard($actor, $export, $database, $reason));
    }

    /** @param  DatabaseExport  $export  Locked by the caller. */
    public function discard(User|string $actor, DatabaseExport $export, ?ManagedDatabase $database, DatabaseExportDeletionReason $reason): void
    {
        if ($export->status->isOpen()) {
            $this->stop($export);
        }

        $export->update(['status' => DatabaseExportStatus::Deleted, 'deletion_reason' => $reason]);

        DeleteDatabaseExportObjectJob::dispatch($export->id)->afterCommit();

        if ($database !== null) {
            DatabaseAudit::record($actor, DatabaseAudit::EXPORT_DELETED, $database, [
                'export_id' => $export->id,
                'reason' => $reason->value,
            ]);
        }
    }

    /** One no node has claimed never runs; a claimed one is asked to stop, and what it still uploads is deleted. */
    private function stop(DatabaseExport $export): void
    {
        $command = AgentCommand::query()->whereKey($export->agent_command_id)->lockForUpdate()->first();

        if ($command === null) {
            return;
        }

        if ($command->status === AgentCommandStatus::Pending) {
            $command->update([
                'status' => AgentCommandStatus::Cancelled,
                'error_code' => self::CANCELLED_BEFORE_CLAIM,
                'error_message' => 'The export was stopped before a node claimed it.',
            ]);
            $this->commands->eraseUploadUrl($command);

            return;
        }

        if (in_array($command->status, [AgentCommandStatus::Claimed, AgentCommandStatus::Running], true) && $command->cancel_requested_at === null) {
            $command->update(['cancel_requested_at' => now()]);
        }
    }
}
