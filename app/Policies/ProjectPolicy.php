<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\ProjectStatus;
use App\Enums\WorkspaceRole;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\User;
use App\Services\ApiToken\TokenWorkspaceBinding;

/**
 * Access goes through the workspace that owns the project: any member reads,
 * owners and members change and deploy, viewers never change anything and never
 * read a secret value (revealing one is `update`). Admins signed in to the
 * Console keep every power; a request made with a personal access token never
 * does, and reaches only its token's workspace.
 * Everyone else gets the generic 403.
 */
final class ProjectPolicy
{
    /**
     * Perform pre-authorization checks. A request made with a personal
     * access token never gets the admin bypass, and reaches only projects of
     * the token's workspace: anything else, including a project moved out of
     * it later, is denied before the role is read. A token that is not this
     * app's model or has no workspace is denied everything (fail closed).
     * Abilities without a project answer only `viewAny` for a token; creating
     * a project is not something a token does.
     */
    public function before(User $user, string $ability, mixed ...$arguments): ?bool
    {
        if ($user->actsThroughAccessToken()) {
            $project = $arguments[0] ?? null;

            if (! $project instanceof Project) {
                $token = $user->currentAccessToken();
                $bound = $token instanceof PersonalAccessToken && $token->workspace_id !== null;

                return $bound && $ability === 'viewAny' ? null : false;
            }

            return TokenWorkspaceBinding::verdict($user, $project);
        }

        if ($user->isAdmin()) {
            return true;
        }

        return null;
    }

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Project $project): bool
    {
        return $this->roleOf($user, $project) !== null;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can update the model, its environment
     * variables included, and read a secret value.
     */
    public function update(User $user, Project $project): bool
    {
        return $this->managesProjects($user, $project);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Project $project): bool
    {
        return $this->managesProjects($user, $project);
    }

    /**
     * Determine whether the user can trigger deployment for the model.
     */
    public function deploy(User $user, Project $project): bool
    {
        if ($project->status === ProjectStatus::Suspended) {
            return false;
        }

        return $this->managesProjects($user, $project);
    }

    /**
     * Determine whether the user can cancel a deployment. Unlike deploying, this
     * stays allowed on a suspended project: it only ever stops work.
     */
    public function cancelDeployment(User $user, Project $project): bool
    {
        return $this->managesProjects($user, $project);
    }

    /**
     * Determine whether the user can stop the project.
     */
    public function stop(User $user, Project $project): bool
    {
        return false;
    }

    /**
     * Determine whether the user can suspend the project.
     */
    public function suspend(User $user, Project $project): bool
    {
        return false;
    }

    /**
     * Determine whether the user can lift a suspension. Admin-only via before().
     */
    public function unsuspend(User $user, Project $project): bool
    {
        return false;
    }

    /**
     * Determine whether the user can request workload reconciliation.
     * Admin-only via before().
     */
    public function reconcile(User $user, Project $project): bool
    {
        return false;
    }

    /**
     * Determine whether a deployment this user asked for earlier may start
     * now (AttachedProjectDeployer). Like `deploy`, by role alone: it was
     * allowed when they asked, and a second factor lost since, or required
     * since, must not leave the team's app on a password that was already
     * replaced. Never check it for a request someone makes now.
     */
    public function continueDeploy(User $user, Project $project): bool
    {
        return $project->status !== ProjectStatus::Suspended
            && $project->workspace?->roleOf($user)?->managesProjects() === true;
    }

    private function managesProjects(User $user, Project $project): bool
    {
        return $this->roleOf($user, $project)?->managesProjects() === true;
    }

    private function roleOf(User $user, Project $project): ?WorkspaceRole
    {
        return $project->workspace_id === null ? null : $project->workspace?->authorizedRoleOf($user);
    }
}
