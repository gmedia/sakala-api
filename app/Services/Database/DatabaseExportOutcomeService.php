<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseExportStatus;
use App\Jobs\Database\DeleteDatabaseExportObjectJob;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\DatabaseExport;
use App\Models\ManagedDatabase;
use App\Models\Workspace;
use App\Support\Database\DatabaseAudit;
use App\Support\Database\DatabaseExportFailure;

/**
 * What the node's report on an ExportDatabase means for its export. Called
 * inside the transaction that closes the command, with the command and then
 * the database row locked (DatabaseCommandOutcomeService); the export row is
 * locked last. A report never brings back an export that ended meanwhile: its
 * object is deleted instead.
 */
final class DatabaseExportOutcomeService
{
    public function __construct(
        private readonly DatabaseCommandService $commands,
    ) {}

    /** The node starts now. From here the attempt counts, unless the node says the dump never ran. */
    public function claimed(AgentCommand $command): void
    {
        DatabaseExport::query()
            ->where('agent_command_id', $command->id)
            ->where('status', DatabaseExportStatus::Queued)
            ->update(['status' => DatabaseExportStatus::Running, 'started_at' => now(), 'updated_at' => now()]);
    }

    public function completed(AgentNode $agent, AgentCommand $command, ManagedDatabase $database): bool
    {
        $this->commands->eraseUploadUrl($command);
        $export = $this->lockOpen($command);

        if ($export === null) {
            return false;
        }

        if (! $this->isResultOf($command, $export, $database)) {
            return $this->end($agent, $command, $export, $database, DatabaseExportFailure::RESULT_INVALID);
        }

        // Read now, not when the export was asked for.
        if (Workspace::query()->whereKey($database->workspace_id)->whereNotNull('database_exports_blocked_at')->exists()) {
            return $this->end($agent, $command, $export, $database, DatabaseExportFailure::BLOCKED);
        }

        $export->update([
            'status' => DatabaseExportStatus::Ready,
            'size_bytes' => $command->result['size_bytes'] ?? null,
            'sha256' => $command->result['sha256'] ?? null,
            'ready_at' => now(),
        ]);

        DatabaseAudit::record($agent, DatabaseAudit::EXPORT_READY, $database, [
            'export_id' => $export->id,
            'command_id' => $command->id,
            'size_bytes' => $export->size_bytes,
        ]);

        return true;
    }

    public function failed(AgentNode|string $actor, AgentCommand $command, ManagedDatabase $database, string $errorCode): bool
    {
        $this->commands->eraseUploadUrl($command);
        $export = $this->lockOpen($command);

        return $export !== null && $this->end($actor, $command, $export, $database, $errorCode);
    }

    private function end(AgentNode|string $actor, AgentCommand $command, DatabaseExport $export, ManagedDatabase $database, string $errorCode): bool
    {
        $export->update([
            'status' => DatabaseExportStatus::Failed,
            'error_code' => $errorCode,
            'started_at' => DatabaseExportFailure::dumpNeverRan($errorCode) ? null : $export->started_at,
        ]);

        // The upload may have finished before the failure.
        DeleteDatabaseExportObjectJob::dispatch($export->id)->afterCommit();

        DatabaseAudit::record($actor, DatabaseAudit::EXPORT_FAILED, $database, [
            'export_id' => $export->id,
            'command_id' => $command->id,
            'error_code' => $errorCode,
        ]);

        return true;
    }

    /** The command's export while it is open; one that already ended only loses its object. */
    private function lockOpen(AgentCommand $command): ?DatabaseExport
    {
        $export = DatabaseExport::query()->where('agent_command_id', $command->id)->lockForUpdate()->first();

        if ($export === null || $export->status->isOpen()) {
            return $export;
        }

        DeleteDatabaseExportObjectJob::dispatch($export->id)->afterCommit();

        return null;
    }

    private function isResultOf(AgentCommand $command, DatabaseExport $export, ManagedDatabase $database): bool
    {
        $result = $command->result ?? [];
        $size = $result['size_bytes'] ?? null;
        $sha256 = $result['sha256'] ?? null;

        return ($result['database'] ?? null) === $database->pg_database
            && ($result['object_key'] ?? null) === $export->object_key
            && is_int($size) && $size > 0 && $size <= DatabaseExportRules::maxFileBytes()
            && is_string($sha256) && preg_match('/^[0-9a-f]{64}$/D', $sha256) === 1;
    }
}
