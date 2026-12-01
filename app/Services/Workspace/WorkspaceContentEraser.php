<?php

declare(strict_types=1);

namespace App\Services\Workspace;

use App\Actions\Bucket\DeleteBucketAction;
use App\Actions\Database\DeleteDatabaseAction;
use App\Actions\Project\DeleteProjectAction;
use App\Actions\Project\PurgeDeletedProjectsAction;
use App\Actions\Valkey\DeleteValkeyAction;
use App\Models\ManagedBucket;
use App\Models\ManagedDatabase;
use App\Models\ManagedValkey;
use App\Models\Project;
use App\Models\User;

/**
 * Empties workspaces that are about to be deleted without a person choosing
 * each item: a personal workspace and class seats with their account, and a
 * class seat at the end of its class (ADR-026). Shared by DeleteAccountAction
 * and ClassSeatEraser so both take the same path:
 *
 * 1. requestDeletion(): every project through DeleteProjectAction (its
 *    workload stops, the row waits for the purge window), then every
 *    database, bucket, and Valkey store dropped on its node. The list is
 *    read without a lock, so each delete checks again under the row lock
 *    that the item is still in the workspace it was read from: a project
 *    and its resources a participant moved out of a class seat meanwhile
 *    (MoveProjectToWorkspaceAction locks the same rows) are left alone. Each commits on
 *    its own, outside the caller's final transaction; one whose creation a
 *    node is still running throws its BUSY exception, and the caller tries
 *    again later.
 * 2. Under the caller's workspace row locks: holdsContent() must be false,
 *    then releaseDeletedProjects() erases the secrets of the deleted projects
 *    and detaches them, so the workspace rows can be deleted (projects
 *    RESTRICT, managed resources being dropped are set null by their key).
 */
final class WorkspaceContentEraser
{
    public function __construct(
        private readonly DeleteProjectAction $deleteProject,
        private readonly DeleteDatabaseAction $deleteDatabase,
        private readonly DeleteBucketAction $deleteBucket,
        private readonly DeleteValkeyAction $deleteValkey,
        private readonly PurgeDeletedProjectsAction $purge,
    ) {}

    /**
     * @param  list<string>  $workspaceIds  Never empty in a query: an empty list does nothing.
     * @param  User|string  $actor  The person, or a system actor ID for the audit trail.
     */
    public function requestDeletion(array $workspaceIds, User|string $actor, string $reason): void
    {
        if ($workspaceIds === []) {
            return;
        }

        $user = $actor instanceof User ? $actor : null;

        Project::query()
            ->whereIn('workspace_id', $workspaceIds)
            ->each(fn (Project $project) => $this->deleteProject->handle($project, $user, expectedWorkspaceId: $project->workspace_id));

        // Their projects are gone, so nothing is attached: each one is
        // dropped on its node, and finishes without a workspace.
        ManagedDatabase::query()
            ->whereIn('workspace_id', $workspaceIds)
            ->holdingWorkspace()
            ->each(fn (ManagedDatabase $database) => $this->deleteDatabase->handle($actor, $database, $reason, $database->workspace_id));

        ManagedBucket::query()
            ->whereIn('workspace_id', $workspaceIds)
            ->holdingWorkspace()
            ->each(fn (ManagedBucket $bucket) => $this->deleteBucket->handle($actor, $bucket, $reason, $bucket->workspace_id));

        ManagedValkey::query()
            ->whereIn('workspace_id', $workspaceIds)
            ->holdingWorkspace()
            ->each(fn (ManagedValkey $valkey) => $this->deleteValkey->handle($actor, $valkey, $reason, $valkey->workspace_id));
    }

    /**
     * Whether a project or a live managed resource is still in one of the
     * workspaces. The caller holds their row locks: creating a project, a
     * database, a bucket, or a store takes the same lock, so the answer stays
     * true until the caller commits.
     *
     * @param  list<string>  $workspaceIds
     */
    public function holdsContent(array $workspaceIds): bool
    {
        if ($workspaceIds === []) {
            return false;
        }

        return Project::query()->whereIn('workspace_id', $workspaceIds)->exists()
            || ManagedDatabase::query()->whereIn('workspace_id', $workspaceIds)->holdingWorkspace()->exists()
            || ManagedBucket::query()->whereIn('workspace_id', $workspaceIds)->holdingWorkspace()->exists()
            || ManagedValkey::query()->whereIn('workspace_id', $workspaceIds)->holdingWorkspace()->exists();
    }

    /**
     * Erases the secrets of the workspaces' deleted projects now instead of at
     * their purge, and detaches them, so the workspaces can be deleted. With
     * $forgetCreator the projects also lose their creator (the account is
     * going). Returns how many projects were released.
     *
     * @param  list<string>  $workspaceIds
     */
    public function releaseDeletedProjects(array $workspaceIds, bool $forgetCreator = false): int
    {
        if ($workspaceIds === []) {
            return 0;
        }

        $projects = Project::onlyTrashed()->whereIn('workspace_id', $workspaceIds)->get();
        $projects->each(fn (Project $project) => $this->purge->eraseSecrets($project));

        Project::onlyTrashed()
            ->whereKey($projects->modelKeys())
            ->update($forgetCreator ? ['user_id' => null, 'workspace_id' => null] : ['workspace_id' => null]);

        return $projects->count();
    }
}
