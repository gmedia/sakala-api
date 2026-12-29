<?php

declare(strict_types=1);

namespace App\Actions\Workspace;

use App\Enums\NotificationCategory;
use App\Enums\WorkspaceRole;
use App\Exceptions\Classroom\ClassroomLastTeacherException;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Database\DatabaseExportNotifier;
use App\Services\Learn\ClassroomStaffAccess;
use App\Services\Notification\UserNotifier;
use App\Support\Workspace\WorkspaceAudit;
use Illuminate\Support\Facades\DB;

/**
 * Owners change roles. Demoting the last owner is refused, promoting someone
 * to owner respects their owned-team cap, and an owner who is demoted loses
 * the invitations they sent, and a teacher demoted to viewer stops being one
 * in the team's classes (ADR-026). The member gets a `workspace`
 * notification unless they changed their own role.
 */
final class ChangeWorkspaceMemberRoleAction
{
    public function __construct(
        private readonly UserNotifier $notifier,
        private readonly DatabaseExportNotifier $exportNotifier,
        private readonly ClassroomStaffAccess $classroomStaff,
    ) {}

    /**
     * @throws ClassroomLastTeacherException when the member is the last teacher of a class of this team and would
     *                                       stop qualifying (ADR-026)
     */
    public function handle(User $actor, Workspace $workspace, WorkspaceMember $member, WorkspaceRole $role): WorkspaceMember
    {
        WorkspaceOwnership::ensureTeam($workspace);

        return DB::transaction(function () use ($actor, $workspace, $member, $role): WorkspaceMember {
            // The user row before the workspace row, the order every path keeps.
            if ($role === WorkspaceRole::Owner) {
                User::query()->whereKey($member->user_id)->lockForUpdate()->firstOrFail();
            }

            WorkspaceOwnership::lock($workspace);

            /** @var WorkspaceMember $locked */
            $locked = WorkspaceMember::query()->whereKey($member->id)->firstOrFail();
            $previous = $locked->role;

            if ($previous === $role) {
                return $locked;
            }

            if ($role !== WorkspaceRole::Owner) {
                WorkspaceOwnership::ensureAnotherOwner($workspace, $locked);
            } else {
                /** @var User $target */
                $target = User::query()->whereKey($locked->user_id)->firstOrFail();
                WorkspaceOwnership::ensureCanOwnAnotherTeam($target, actingForSelf: $target->id === $actor->id);
            }

            $locked->update([
                'role' => $role,
                'owner_since' => $role === WorkspaceRole::Owner ? now() : null,
            ]);

            if ($previous === WorkspaceRole::Owner) {
                WorkspaceOwnership::revokeInvitationsSentBy($actor, $locked->user_id, reason: 'inviter_lost_role', workspace: $workspace);
            }

            // A teacher demoted to viewer no longer qualifies (ADR-026).
            if (! $role->managesProjects()) {
                $this->classroomStaff->dropLapsedStaff($actor, $workspace, $locked->user_id, 'demoted_in_host');
            }

            WorkspaceAudit::record($actor, 'workspace.member_role_changed', $workspace, [
                'member_user_id' => $locked->user_id,
                'from' => $previous->value,
                'to' => $role->value,
            ]);

            if ($locked->user_id !== $actor->id) {
                $this->notifier->send(
                    User::query()->find($locked->user_id),
                    NotificationCategory::Workspace,
                    'Peranmu di tim berubah',
                    "{$actor->name} mengubah peranmu di {$workspace->name} dari {$previous->label()} menjadi {$role->label()}.",
                    workspaceId: $workspace->id,
                );
            }

            if (isset($target)) {
                $this->exportNotifier->ownerAdded($target, $workspace);
            }

            return $locked;
        });
    }
}
