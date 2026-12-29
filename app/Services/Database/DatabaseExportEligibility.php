<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\AgentCommandType;
use App\Enums\DatabaseExportStatus;
use App\Enums\DatabaseStatus;
use App\Exceptions\Database\DatabaseExportInProgressException;
use App\Exceptions\Database\DatabaseExportLimitReachedException;
use App\Exceptions\Database\DatabaseExportsSuspendedException;
use App\Exceptions\Database\DatabaseExportStorageFullException;
use App\Exceptions\Database\DatabaseExportTooLargeException;
use App\Exceptions\Database\DatabaseExportUnavailableException;
use App\Exceptions\Database\DatabaseNotReadyException;
use App\Exceptions\Database\DatabaseRuleException;
use App\Models\DatabaseExport;
use App\Models\ManagedDatabase;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether an export of a database may be asked for now. The status page shows
 * the answer; RequestDatabaseExportAction asks again under its locks, where
 * it decides. Who may ask is DatabaseExportPolicy.
 */
final class DatabaseExportEligibility
{
    public function refusal(ManagedDatabase $database, Workspace $workspace): ?DatabaseRuleException
    {
        return match (true) {
            ! $database->status->isProvisioned() => new DatabaseNotReadyException($database->status),
            $workspace->database_exports_blocked_at !== null => new DatabaseExportsSuspendedException,
            ! $this->nodeCanExport($database) => new DatabaseExportUnavailableException,
            $this->hasOpenExport($workspace) => new DatabaseExportInProgressException,
            default => $this->tooLarge($database)
                ?? $this->limitReached($database, $workspace)
                ?? $this->storageFull($workspace),
        };
    }

    /**
     * The node says it can, and the object storage it runs is the one the
     * API's key and URLs are for: the agent refuses any other origin.
     */
    private function nodeCanExport(ManagedDatabase $database): bool
    {
        $node = $database->node;
        $storage = $node?->objectStorage();

        return $node !== null
            && $storage !== null
            && $node->hasCapability(AgentCommandType::DATABASE_EXPORTS_CAPABILITY)
            && rtrim($storage->endpoint, '/') === DatabaseExportStorage::endpoint();
    }

    private function hasOpenExport(Workspace $workspace): bool
    {
        return DatabaseExport::query()->where('workspace_id', $workspace->id)->open()->exists();
    }

    /** By the last reported size; the agent measures again before it starts. */
    private function tooLarge(ManagedDatabase $database): ?DatabaseExportTooLargeException
    {
        $max = DatabaseExportRules::maxDatabaseBytes();

        return $database->size_bytes === null || $database->size_bytes <= $max
            ? null
            : new DatabaseExportTooLargeException($database->size_bytes, $max, $database->status === DatabaseStatus::Locked);
    }

    private function limitReached(ManagedDatabase $database, Workspace $workspace): ?DatabaseExportLimitReachedException
    {
        $limits = [
            [DatabaseExportLimitReachedException::SCOPE_DATABASE, 'database_id', $database->id, DatabaseExportRules::maxPerDatabase()],
            [DatabaseExportLimitReachedException::SCOPE_WORKSPACE, 'workspace_id', $workspace->id, DatabaseExportRules::maxPerWorkspace()],
        ];

        foreach ($limits as [$scope, $column, $id, $limit]) {
            // The newest `$limit` attempts: with that many, the oldest of them has to leave the window first.
            $attempts = DatabaseExport::query()
                ->where($column, $id)
                ->attemptedSince(DatabaseExportRules::windowStart())
                ->orderByDesc('created_at')
                ->limit($limit)
                ->pluck('created_at');

            if ($attempts->count() >= $limit) {
                /** @var CarbonImmutable $oldest */
                $oldest = $attempts->last();

                return new DatabaseExportLimitReachedException($scope, $limit, $oldest->addHours(DatabaseExportRules::WINDOW_HOURS));
            }
        }

        return null;
    }

    /**
     * Every open export may still write the largest file; a finished one takes
     * its own size until the bucket confirmed it is gone. The workspace's own
     * file does not count: a new export replaces it.
     */
    private function storageFull(Workspace $workspace): ?DatabaseExportStorageFullException
    {
        $file = DatabaseExportRules::maxFileBytes();
        $others = static fn (): Builder => DatabaseExport::query()
            ->where(fn (Builder $query): Builder => $query->where('workspace_id', '!=', $workspace->id)->orWhereNull('workspace_id'));

        $reserved = $others()->open()->count() * $file;
        $stored = (int) $others()
            ->whereNotIn('status', DatabaseExportStatus::openCases())
            ->whereNull('object_deleted_at')
            ->sum('size_bytes');

        return $reserved + $stored + $file > DatabaseExportRules::bucketQuotaBytes()
            ? new DatabaseExportStorageFullException
            : null;
    }
}
