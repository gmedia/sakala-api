<?php

declare(strict_types=1);

namespace App\Actions\Workspace;

use App\Actions\Project\PurgeDeletedProjectsAction;
use App\Exceptions\Workspace\WorkspaceNotEmptyException;
use App\Models\Classroom;
use App\Models\ManagedBucket;
use App\Models\ManagedDatabase;
use App\Models\ManagedValkey;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Workspace\WorkspaceAudit;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a team that has no projects, managed databases, managed buckets, or managed Valkey stores left. The workspace row is locked, and
 * creating a project takes the same lock, so none can appear in between.
 * Soft-deleted projects keep waiting for the purge without a workspace, and
 * their secrets are erased now, as when an account is deleted. Members and
 * pending invitations go with the workspace.
 */
final class DeleteTeamWorkspaceAction
{
    public function __construct(
        private readonly PurgeDeletedProjectsAction $purge,
    ) {}

    public function handle(User $actor, Workspace $workspace): void
    {
        WorkspaceOwnership::ensureTeam($workspace);

        DB::transaction(function () use ($actor, $workspace): void {
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();

            $projects = Project::query()->where('workspace_id', $workspace->id)->count();
            // A database on its way out does not hold the team: its row keeps
            // going without a workspace until the node drops it.
            $databases = ManagedDatabase::query()->where('workspace_id', $workspace->id)->holdingWorkspace()->count();
            // The same for a bucket being deleted.
            $buckets = ManagedBucket::query()->where('workspace_id', $workspace->id)->holdingWorkspace()->count();
            // And for a Valkey store being deleted (ADR-023).
            $valkeys = ManagedValkey::query()->where('workspace_id', $workspace->id)->holdingWorkspace()->count();
            // A host keeps its classes, whatever their status (ADR-026); creating
            // one takes the same row lock.
            $classrooms = Classroom::query()->where('host_workspace_id', $workspace->id)->count();

            if ($projects > 0 || $databases > 0 || $buckets > 0 || $valkeys > 0 || $classrooms > 0) {
                throw new WorkspaceNotEmptyException($projects, $databases, $buckets, $valkeys, $classrooms);
            }

            Project::onlyTrashed()->where('workspace_id', $workspace->id)->get()
                ->each(fn (Project $project) => $this->purge->eraseSecrets($project));
            Project::onlyTrashed()->where('workspace_id', $workspace->id)->update(['workspace_id' => null]);

            WorkspaceAudit::record($actor, 'workspace.deleted', $workspace);

            $workspace->delete();
        });
    }
}
