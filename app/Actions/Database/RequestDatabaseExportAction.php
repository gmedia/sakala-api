<?php

declare(strict_types=1);

namespace App\Actions\Database;

use App\Enums\DatabaseExportDeletionReason;
use App\Enums\DatabaseExportStatus;
use App\Exceptions\Database\DatabaseExportInProgressException;
use App\Exceptions\Database\DatabaseRuleException;
use App\Models\DatabaseExport;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Database\DatabaseCommandService;
use App\Services\Database\DatabaseExportDiscarder;
use App\Services\Database\DatabaseExportEligibility;
use App\Services\Database\DatabaseExportNotifier;
use App\Services\Database\DatabaseExportRules;
use App\Services\Database\DatabaseExportStorage;
use App\Support\Database\DatabaseAudit;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * An owner asks for a file with the contents of a database. The node writes
 * it to the export bucket through a URL signed here for that one object. The
 * workspace keeps one file, so the previous one goes.
 *
 * Counted under the workspace row, then the database row, then a lock on the
 * export bucket's space, which every workspace shares; the partial unique
 * index is the last line for one open export per workspace.
 */
final class RequestDatabaseExportAction
{
    /** Arbitrary, but the same everywhere: serializes reserving space in the export bucket. */
    private const int SPACE_LOCK_KEY = 5_720_260_001;

    public function __construct(
        private readonly DatabaseExportEligibility $eligibility,
        private readonly DatabaseExportStorage $storage,
        private readonly DatabaseCommandService $commands,
        private readonly DatabaseExportDiscarder $discarder,
        private readonly DatabaseExportNotifier $notifier,
    ) {}

    /** @throws DatabaseRuleException */
    public function handle(User $actor, Workspace $workspace, ManagedDatabase $database): DatabaseExport
    {
        try {
            return DB::transaction(fn (): DatabaseExport => $this->create($actor, $workspace->id, $database->id));
        } catch (UniqueConstraintViolationException) {
            throw new DatabaseExportInProgressException;
        }
    }

    /** @throws DatabaseRuleException */
    private function create(User $actor, string $workspaceId, string $databaseId): DatabaseExport
    {
        /** @var Workspace $workspace */
        $workspace = Workspace::query()->whereKey($workspaceId)->lockForUpdate()->firstOrFail();
        /** @var ManagedDatabase $database */
        $database = ManagedDatabase::query()->whereKey($databaseId)->lockForUpdate()->with('node')->firstOrFail();

        // It moved to another workspace since the route was resolved.
        if ($database->workspace_id !== $workspace->id) {
            throw new AuthorizationException;
        }

        $this->lockSpace();

        $refusal = $this->eligibility->accountRefusal($actor, $workspace) ?? $this->eligibility->refusal($database, $workspace);

        if ($refusal !== null) {
            throw $refusal;
        }

        DatabaseExport::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', DatabaseExportStatus::Ready)
            ->with('database')
            ->lockForUpdate()
            ->get()
            ->each(fn (DatabaseExport $previous) => $this->discarder->discard($actor, $previous, $previous->database, DatabaseExportDeletionReason::Replaced));

        $now = CarbonImmutable::now();
        $expiresAt = $now->addHours(DatabaseExportRules::lifetimeHours());
        $key = DatabaseExportStorage::newKey($expiresAt);
        $command = $this->commands->export($database, $this->storage->uploadUrl($key, $now->addMinutes(DatabaseExportRules::UPLOAD_URL_MINUTES)));

        $export = DatabaseExport::query()->create([
            'database_id' => $database->id,
            'workspace_id' => $workspace->id,
            'requested_by' => $actor->id,
            'agent_command_id' => $command->id,
            'status' => DatabaseExportStatus::Queued,
            'object_key' => $key,
            'expires_at' => $expiresAt,
        ]);

        DatabaseAudit::record($actor, DatabaseAudit::EXPORT_REQUESTED, $database, [
            'export_id' => $export->id,
            'command_id' => $command->id,
            'size_bytes' => $database->size_bytes,
        ]);
        $this->notifier->requested($actor, $workspace, $database);

        return $export;
    }

    /** Held until the transaction ends. SQLite, in tests, has one writer anyway. */
    private function lockSpace(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(?)', [self::SPACE_LOCK_KEY]);
        }
    }
}
