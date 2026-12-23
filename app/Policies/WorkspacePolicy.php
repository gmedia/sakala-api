<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ApiToken\TokenWorkspaceBinding;

/**
 * Members read the workspace and its member list; owners manage members,
 * invitations, and the workspace; owners and members create projects in it.
 * Rules that depend on the workspace being a team (rename, delete, invite,
 * leave) are answered by the actions with WORKSPACE_IS_PERSONAL, so the owner
 * of a personal workspace learns why. Non-members get the generic 403.
 *
 * A class seat (ADR-026) is refused here for rename, delete, member
 * management, and leaving, whatever the role, and again by the actions with
 * WORKSPACE_MANAGED_BY_CLASSROOM: its participant owns it but cannot remove
 * the teachers or invite anyone, and the teachers cannot leave it. Only the
 * class changes its members.
 *
 * A member without two-factor authentication in a team that requires it gets
 * WORKSPACE_TWO_FACTOR_REQUIRED for everything but `viewMembership` and
 * `leave` (Workspace::authorizedRoleOf()).
 *
 * No admin bypass: admin management of workspaces belongs to the admin API.
 */
final class WorkspacePolicy
{
    /**
     * A request made with a personal access token reaches only its token's
     * workspace, and there only what the role allows. No token route reads
     * or changes a workspace today; this keeps it so.
     */
    public function before(User $user, string $ability, mixed ...$arguments): ?bool
    {
        return $user->actsThroughAccessToken() ? TokenWorkspaceBinding::verdictFor($user, $arguments) : null;
    }

    /**
     * The workspace itself, as the caller's own list shows it. The one read
     * left to a member the team shut out for want of two-factor
     * authentication, so the Console can explain. What is in the workspace is
     * `view`.
     */
    public function viewMembership(User $user, Workspace $workspace): bool
    {
        return $workspace->roleOf($user) !== null;
    }

    public function view(User $user, Workspace $workspace): bool
    {
        return $workspace->authorizedRoleOf($user) !== null;
    }

    public function createProject(User $user, Workspace $workspace): bool
    {
        return $workspace->authorizedRoleOf($user)?->managesProjects() === true;
    }

    public function update(User $user, Workspace $workspace): bool
    {
        return ! $workspace->isClassSeat() && $workspace->authorizedRoleOf($user) === WorkspaceRole::Owner;
    }

    public function delete(User $user, Workspace $workspace): bool
    {
        return $this->update($user, $workspace);
    }

    public function manageMembers(User $user, Workspace $workspace): bool
    {
        return $this->update($user, $workspace);
    }

    /** Also open to a member the team shut out for want of two-factor authentication. */
    public function leave(User $user, Workspace $workspace): bool
    {
        return ! $workspace->isClassSeat() && $this->viewMembership($user, $workspace);
    }
}
