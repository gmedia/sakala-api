<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseExportNotice;
use App\Enums\WorkspaceRole;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Notifications\Database\DatabaseExportNotification;
use Illuminate\Support\Facades\Notification;

/**
 * Tells every owner of the workspace, the one who did it included, that
 * someone asked for a file with the contents of a database, and that someone
 * took the first link to it, so misuse is noticed. Preferences do not apply.
 */
final class DatabaseExportNotifier
{
    public function requested(User $actor, Workspace $workspace, ManagedDatabase $database): void
    {
        $this->send(DatabaseExportNotice::Requested, $actor, $workspace, $database);
    }

    public function linkIssued(User $actor, Workspace $workspace, ManagedDatabase $database): void
    {
        $this->send(DatabaseExportNotice::LinkIssued, $actor, $workspace, $database);
    }

    private function send(DatabaseExportNotice $notice, User $actor, Workspace $workspace, ManagedDatabase $database): void
    {
        $owners = User::query()
            ->whereIn('id', WorkspaceMember::query()
                ->select('user_id')
                ->where('workspace_id', $workspace->id)
                ->where('role', WorkspaceRole::Owner))
            ->orderBy('id')
            ->get();

        Notification::send($owners, new DatabaseExportNotification(
            notice: $notice,
            databaseId: $database->id,
            databaseName: $database->name,
            workspaceId: $workspace->id,
            workspaceName: $workspace->name,
            actorName: $actor->name,
            happenedAt: now()->toImmutable(),
        ));
    }
}
