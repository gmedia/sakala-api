<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\Workspace;
use App\Support\Database\DatabaseAudit;

/**
 * Closes the exports of a workspace from the moment one of its projects is
 * suspended (`workspaces.database_exports_blocked_at`). It is stored on the
 * workspace so that deleting the project, or detaching the database, does not
 * open them again: only an admin does, by lifting the suspension, or with
 * `database-exports:unblock` once the project is gone. An obstacle to someone
 * carrying off what a phishing page collected, not a guarantee.
 */
final class DatabaseExportBlock
{
    /** A project of the workspace was suspended. */
    public function close(?string $workspaceId): void
    {
        if ($workspaceId !== null) {
            Workspace::query()
                ->whereKey($workspaceId)
                ->whereNull('database_exports_blocked_at')
                ->update(['database_exports_blocked_at' => now()]);
        }
    }

    /**
     * An admin lifted a suspension. Stays closed while another project of the
     * workspace is suspended, a deleted one included.
     */
    public function openAfterUnsuspension(?string $workspaceId): void
    {
        if ($workspaceId === null
            || Project::withTrashed()->where('workspace_id', $workspaceId)->where('status', ProjectStatus::Suspended)->exists()) {
            return;
        }

        Workspace::query()->whereKey($workspaceId)->update(['database_exports_blocked_at' => null]);
    }

    /** A database or project left a workspace whose exports are closed: they are closed where it goes too. */
    public function follow(Workspace $from, Workspace $to): void
    {
        if ($from->database_exports_blocked_at !== null) {
            $this->close($to->id);
        }
    }

    /** Whether an admin still has a suspension to lift, which opens the exports by itself. */
    public function hasLiveSuspension(Workspace $workspace): bool
    {
        return Project::query()->where('workspace_id', $workspace->id)->where('status', ProjectStatus::Suspended)->exists();
    }

    /** `database-exports:unblock`. Returns whether they were closed. */
    public function openByOperator(Workspace $workspace, string $reason): bool
    {
        $opened = Workspace::query()
            ->whereKey($workspace->id)
            ->whereNotNull('database_exports_blocked_at')
            ->update(['database_exports_blocked_at' => null]) === 1;

        if ($opened) {
            DatabaseAudit::recordForWorkspace(DatabaseAudit::EXPORTS_UNBLOCKED, $workspace, ['reason' => $reason], DatabaseAudit::EXPORT_UNBLOCK_ACTOR);
        }

        return $opened;
    }
}
