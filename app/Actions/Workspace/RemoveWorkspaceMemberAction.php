<?php

declare(strict_types=1);

namespace App\Actions\Workspace;

use App\Actions\ApiToken\RevokeMembershipApiTokensAction;
use App\Enums\NotificationCategory;
use App\Exceptions\Classroom\ClassroomLastTeacherException;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Learn\ClassroomStaffAccess;
use App\Services\Notification\UserNotifier;
use App\Support\Workspace\WorkspaceAudit;
use Illuminate\Support\Facades\DB;

/**
 * Removes a member, or the caller when leaving. Access ends with the row: every
 * request checks membership afresh. The last owner can be neither removed nor
 * leave. Projects stay with the workspace, the invitations the member
 * sent are revoked, their personal access tokens for it are deleted, and as
 * staff of the team's classes they lose its class
 * seats (ADR-026); the last teacher of a class is refused instead. A removed member gets a `workspace` notification; one who
 * leaves does not.
 */
final class RemoveWorkspaceMemberAction
{
    public function __construct(
        private readonly UserNotifier $notifier,
        private readonly ClassroomStaffAccess $classroomStaff,
        private readonly RevokeMembershipApiTokensAction $revokeTokens,
    ) {}

    /**
     * @throws ClassroomLastTeacherException when the member is the last teacher of a class of this team and would
     *                                       stop qualifying (ADR-026)
     */
    public function handle(User $actor, Workspace $workspace, WorkspaceMember $member): void
    {
        WorkspaceOwnership::ensureTeam($workspace);

        DB::transaction(function () use ($actor, $workspace, $member): void {
            WorkspaceOwnership::lock($workspace);

            /** @var WorkspaceMember $locked */
            $locked = WorkspaceMember::query()->whereKey($member->id)->firstOrFail();

            WorkspaceOwnership::ensureAnotherOwner($workspace, $locked);

            $locked->delete();

            // Their personal access tokens for this workspace (api #130). Token
            // creation waits for the workspace row lock held here, so none
            // can appear for them afterwards.
            $this->revokeTokens->handle($actor, $locked->user_id, [$workspace->id]);

            WorkspaceOwnership::revokeInvitationsSentBy($actor, $locked->user_id, reason: 'inviter_lost_role', workspace: $workspace);

            $leaving = $locked->user_id === $actor->id;

            // Staff of this team's classes lose its class seats with it (ADR-026).
            $this->classroomStaff->dropLapsedStaff($actor, $workspace, $locked->user_id, $leaving ? 'left_host' : 'removed_from_host');

            WorkspaceAudit::record($actor, $leaving ? 'workspace.member_left' : 'workspace.member_removed', $workspace, [
                'member_user_id' => $locked->user_id,
                'role' => $locked->role->value,
            ]);

            if (! $leaving) {
                // No workspace_id: the removed member can no longer open it.
                $this->notifier->send(
                    User::query()->find($locked->user_id),
                    NotificationCategory::Workspace,
                    'Kamu dikeluarkan dari tim',
                    "{$actor->name} mengeluarkanmu dari {$workspace->name}. Proyek tim itu tidak bisa kamu buka lagi.",
                );
            }
        });
    }
}
