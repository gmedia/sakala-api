<?php

declare(strict_types=1);

namespace App\Actions\Database;

use App\Data\Database\DatabaseExportLinkData;
use App\Enums\DatabaseExportDeletionReason;
use App\Enums\DatabaseExportStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\Database\DatabaseExportCredentialsNewException;
use App\Exceptions\Database\DatabaseExportGoneException;
use App\Exceptions\Database\DatabaseExportNotReadyException;
use App\Exceptions\Database\DatabaseExportOwnerNewException;
use App\Exceptions\Database\DatabaseExportsSuspendedException;
use App\Exceptions\Database\DatabaseExportStorageUnavailableException;
use App\Exceptions\TwoFactor\RecentAuthenticationRequiredException;
use App\Models\DatabaseExport;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Auth\RecentAuthentication;
use App\Services\Database\DatabaseExportEligibility;
use App\Services\Database\DatabaseExportNotifier;
use App\Services\Database\DatabaseExportRules;
use App\Services\Database\DatabaseExportStorage;
use App\Support\Database\DatabaseAudit;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * Hands an owner a link to a finished export: 5 minutes, for that one file.
 * Everything is checked now, not when the export was asked for: the role in
 * the workspace the database is in today, a suspension since, the lifetime,
 * and a confirmation made after the export was asked for. The file is looked up
 * first, because the browser would leave the Console for the storage's own
 * error page, with the link in its address bar. Recorded before the
 * link exists; the first one tells every owner.
 */
final class IssueDatabaseExportLinkAction
{
    public function __construct(
        private readonly DatabaseExportStorage $storage,
        private readonly DatabaseExportEligibility $eligibility,
        private readonly RecentAuthentication $authentication,
        private readonly DatabaseExportNotifier $notifier,
    ) {}

    /**
     * @throws AuthorizationException when the account no longer owns the database's workspace
     * @throws RecentAuthenticationRequiredException
     * @throws DatabaseExportsSuspendedException
     * @throws DatabaseExportNotReadyException
     * @throws DatabaseExportGoneException
     * @throws DatabaseExportCredentialsNewException
     * @throws DatabaseExportOwnerNewException
     * @throws DatabaseExportStorageUnavailableException
     */
    public function handle(User $actor, DatabaseExport $export, Session $session): DatabaseExportLinkData
    {
        // Outside the transaction: it waits for the network.
        $fileIsMissing = $export->isDownloadable() && ! $this->storage->has($export);

        $export = DB::transaction(function () use ($actor, $export, $session, $fileIsMissing): DatabaseExport {
            /** @var DatabaseExport $locked */
            $locked = DatabaseExport::query()->whereKey($export->id)->lockForUpdate()->firstOrFail();
            $database = ManagedDatabase::query()->find($locked->database_id);
            $workspace = $database === null ? null : Workspace::query()->find($database->workspace_id);

            if ($database === null || $workspace === null || $workspace->authorizedRoleOf($actor) !== WorkspaceRole::Owner) {
                throw new AuthorizationException;
            }

            if ($workspace->database_exports_blocked_at !== null) {
                throw new DatabaseExportsSuspendedException;
            }

            if (! $locked->isDownloadable()) {
                throw match ($locked->status) {
                    DatabaseExportStatus::Queued, DatabaseExportStatus::Running, DatabaseExportStatus::Failed => new DatabaseExportNotReadyException($locked->status),
                    DatabaseExportStatus::Ready, DatabaseExportStatus::Deleted => new DatabaseExportGoneException($locked->deletion_reason ?? DatabaseExportDeletionReason::Expired),
                };
            }

            if (($refusal = $this->eligibility->accountRefusal($actor, $workspace)) !== null) {
                throw $refusal;
            }

            $this->authentication->ensureSince($session, $actor, $locked->created_at);

            if ($fileIsMissing) {
                throw new DatabaseExportGoneException(DatabaseExportDeletionReason::Operator);
            }

            $first = $locked->first_link_at === null;
            $locked->update([
                'first_link_at' => $locked->first_link_at ?? now(),
                'last_link_at' => now(),
                'last_link_by' => $actor->id,
            ]);

            DatabaseAudit::record($actor, DatabaseAudit::EXPORT_LINK_ISSUED, $database, [
                'export_id' => $locked->id,
                'size_bytes' => $locked->size_bytes,
                'first' => $first,
            ]);

            if ($first) {
                $this->notifier->linkIssued($actor, $workspace, $database);
            }

            return $locked->setRelation('database', $database);
        });

        // Not past the file's own lifetime, which has at least a moment left.
        $expiresAt = CarbonImmutable::now()->addMinutes(DatabaseExportRules::LINK_MINUTES)->min($export->expires_at);
        $filename = DatabaseExportStorage::filename($export->database, $export);

        return new DatabaseExportLinkData($this->storage->downloadUrl($export, $filename, $expiresAt), $expiresAt, $filename, $export);
    }
}
