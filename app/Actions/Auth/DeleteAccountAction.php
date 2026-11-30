<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Actions\Bucket\DeleteBucketAction;
use App\Actions\Database\DeleteDatabaseAction;
use App\Actions\Profile\RemoveAvatarAction;
use App\Actions\Project\DeleteProjectAction;
use App\Actions\Project\PurgeDeletedProjectsAction;
use App\Actions\Valkey\DeleteValkeyAction;
use App\Actions\Workspace\WorkspaceOwnership;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\WorkspaceRole;
use App\Enums\WorkspaceType;
use App\Exceptions\Auth\AccountDeletionConflictException;
use App\Exceptions\Auth\AdminAccountDeletionException;
use App\Exceptions\Classroom\ClassroomLastTeacherException;
use App\Exceptions\Workspace\LastWorkspaceOwnerException;
use App\Models\AuditEvent;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\GithubInstallation;
use App\Models\ManagedBucket;
use App\Models\ManagedDatabase;
use App\Models\ManagedValkey;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Notifications\Account\AccountDeletedNotification;
use App\Services\Learn\ClassroomStaffAccess;
use App\Support\Learn\ClassroomAudit;
use App\Support\Workspace\WorkspaceAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Removes the account and everything personal at once. The personal workspace's
 * projects leave through the normal delete path, so their workloads stop and
 * their rows wait for the purge window without an owner; their secrets do not
 * wait. Then the personal workspace goes, and so do the account's memberships.
 *
 * Managed databases, buckets, and Valkey stores of the personal workspace
 * are dropped on their nodes the same way; one whose creation a node is
 * still running answers DATABASE_BUSY, BUCKET_BUSY, or VALKEY_BUSY, and the request can simply be
 * repeated a moment later.
 *
 * Class seats the account owns (ADR-026) go the same way as the personal
 * workspace, and its enrollments end: status `ended`, student number, CSV
 * name and address, and links cleared. The last teacher of a class is
 * refused with CLASSROOM_LAST_TEACHER, like the sole owner of a team.
 *
 * Teams outlive the account. Projects it created on a team stay with the team
 * and lose only their creator. A team it solely owns is deleted with it when
 * empty, and blocks the deletion with LAST_WORKSPACE_OWNER while it still has
 * projects, databases, or buckets: the console asks to hand the team over or empty it
 * first.
 *
 * Every step can run again, so a crash halfway leaves an account that can simply
 * repeat the request. The foreign keys from projects to users and workspaces stay
 * RESTRICT, so a project created meanwhile can make this fail, never leave an
 * orphan running.
 */
final class DeleteAccountAction
{
    private const MAX_ATTEMPTS = 3;

    /** Audit `reason` of a personal database dropped with its account. */
    public const DATABASE_DELETE_REASON = 'account_deleted';

    /** Audit `reason` of a personal bucket deleted with its account. */
    public const BUCKET_DELETE_REASON = 'account_deleted';

    /** Audit `reason` of a personal Valkey store deleted with its account. */
    public const VALKEY_DELETE_REASON = 'account_deleted';

    public function __construct(
        private readonly DeleteProjectAction $deleteProject,
        private readonly DeleteDatabaseAction $deleteDatabase,
        private readonly DeleteBucketAction $deleteBucket,
        private readonly DeleteValkeyAction $deleteValkey,
        private readonly PurgeDeletedProjectsAction $purge,
        private readonly RemoveAvatarAction $removeAvatar,
        private readonly ClassroomStaffAccess $classroomStaff,
    ) {}

    /**
     * @throws LastWorkspaceOwnerException
     * @throws ClassroomLastTeacherException when the account is the last teacher of a class that is not purged
     */
    public function handle(User $user): void
    {
        if ($user->isAdmin()) {
            throw new AdminAccountDeletionException;
        }

        $email = $user->email;
        $emails = array_values(array_filter([$email, $user->pending_email]));

        // Before anything is deleted, so a refusal leaves the account untouched.
        $this->assertNoTeamLeftWithoutOwner($user, lock: false);
        $this->assertNoClassLeftWithoutTeacher($user, lock: false);

        $personalId = $user->personalWorkspace()->value('id');

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            // Class seats the account owns go with it like the personal
            // workspace (ADR-026); read again on every attempt, so a class
            // joined meanwhile is not left behind.
            $seatIds = $this->ownedClassSeatIds($user);
            $ownedIds = array_values(array_filter([$personalId, ...$seatIds]));

            // Outside the final transaction: each delete commits on its own, and
            // cancelling attempts afterwards needs that commit to have happened.
            // Without a personal workspace or a seat there is nothing to delete
            // here: a null ID must never become `workspace_id IS NULL`.
            if ($ownedIds !== []) {
                Project::query()
                    ->whereIn('workspace_id', $ownedIds)
                    ->each(fn (Project $project) => $this->deleteProject->handle($project, $user));

                // Their projects are gone, so nothing is attached: each one is
                // dropped on its node, and finishes without a workspace.
                ManagedDatabase::query()
                    ->whereIn('workspace_id', $ownedIds)
                    ->holdingWorkspace()
                    ->each(fn (ManagedDatabase $database) => $this->deleteDatabase->handle($user, $database, self::DATABASE_DELETE_REASON));

                ManagedBucket::query()
                    ->whereIn('workspace_id', $ownedIds)
                    ->holdingWorkspace()
                    ->each(fn (ManagedBucket $bucket) => $this->deleteBucket->handle($user, $bucket, self::BUCKET_DELETE_REASON));

                ManagedValkey::query()
                    ->whereIn('workspace_id', $ownedIds)
                    ->holdingWorkspace()
                    ->each(fn (ManagedValkey $valkey) => $this->deleteValkey->handle($user, $valkey, self::VALKEY_DELETE_REASON));
            }

            $this->removeAvatar->handle($user);

            if ($this->removeUser($user, $personalId, $seatIds, $emails)) {
                $this->sendConfirmation($email);

                return;
            }
        }

        throw new AccountDeletionConflictException;
    }

    /**
     * @param  list<string>  $seatIds
     * @param  list<string>  $emails
     */
    private function removeUser(User $user, ?string $personalId, array $seatIds, array $emails): bool
    {
        return DB::transaction(function () use ($user, $personalId, $seatIds, $emails): bool {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            // A seat joined since the list was read: start over.
            if ($this->ownedClassSeatIds($user) !== $seatIds) {
                return false;
            }

            $ownedIds = array_values(array_filter([$personalId, ...$seatIds]));

            // The personal workspace and the seats, in ID order.
            if ($ownedIds !== []) {
                Workspace::query()->whereKey($ownedIds)->orderBy('id')->lockForUpdate()->get();
            }

            // Creating a project or a database takes the same locks, so this
            // answer stays true.
            if ($ownedIds !== [] && (
                Project::query()->whereIn('workspace_id', $ownedIds)->exists()
                || ManagedDatabase::query()->whereIn('workspace_id', $ownedIds)->holdingWorkspace()->exists()
                || ManagedBucket::query()->whereIn('workspace_id', $ownedIds)->holdingWorkspace()->exists()
                || ManagedValkey::query()->whereIn('workspace_id', $ownedIds)->holdingWorkspace()->exists()
            )) {
                return false;
            }

            $emptyTeams = $this->assertNoTeamLeftWithoutOwner($user, lock: true);
            $this->assertNoClassLeftWithoutTeacher($user, lock: true);

            $projects = $ownedIds === []
                ? new Collection
                : Project::onlyTrashed()->whereIn('workspace_id', $ownedIds)->get();
            $projects->each(fn (Project $project) => $this->purge->eraseSecrets($project));
            Project::onlyTrashed()->whereKey($projects->modelKeys())->update(['user_id' => null, 'workspace_id' => null]);

            foreach ($emptyTeams as $team) {
                Project::onlyTrashed()->where('workspace_id', $team->id)->get()
                    ->each(fn (Project $project) => $this->purge->eraseSecrets($project));
                Project::onlyTrashed()->where('workspace_id', $team->id)->update(['workspace_id' => null]);
                WorkspaceAudit::record($user, 'workspace.deleted', $team, ['reason' => 'account_deleted']);
                $team->delete();
            }

            // Projects it created on teams stay there, without a creator.
            Project::withTrashed()->where('user_id', $user->id)->update(['user_id' => null]);

            WorkspaceMember::query()->where('user_id', $user->id)->delete();
            WorkspaceOwnership::revokeInvitationsSentBy($user, $user->id, reason: 'account_deleted');

            $this->endEnrollments($user, $seatIds);

            if ($ownedIds !== []) {
                Workspace::query()->whereKey($ownedIds)->delete();
            }

            $installationIds = $user->githubInstallations()->pluck('github_installations.id')->all();

            $user->notifications()->delete();
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();

            AuditEvent::create([
                'actor_type' => User::class,
                'actor_id' => (string) $user->id,
                'action' => 'account.deleted',
                'subject_type' => User::class,
                'subject_id' => (string) $user->id,
                'metadata' => ['deleted_projects' => $projects->count(), 'deleted_teams' => $emptyTeams->count()],
            ]);

            // OAuth accounts, feedback, legal acceptances, and installation links
            // cascade; deployments this user requested keep running history with
            // `requested_by` set to null.
            $user->delete();

            // What only this account connected: it names a GitHub account. A team
            // project still using it keeps it.
            GithubInstallation::query()
                ->whereKey($installationIds)
                ->whereDoesntHave('users')
                ->whereDoesntHave('projects')
                ->delete();

            return true;
        }, 3);
    }

    /**
     * Teams the user owns alone. Those that still have projects refuse the
     * deletion; the empty ones are returned to be deleted with the account.
     *
     * With $lock every team the user owns is locked, in ID order, before sole
     * ownership is decided. Leaving, removing, and demoting take the same row
     * lock, so a co-owner leaving at the same moment is either seen or waits:
     * two owners can never both conclude the other one stays.
     *
     * @return Collection<int, Workspace>
     */
    private function assertNoTeamLeftWithoutOwner(User $user, bool $lock): Collection
    {
        $owned = Workspace::query()
            ->where('type', WorkspaceType::Team)
            ->whereIn('id', WorkspaceMember::query()
                ->select('workspace_id')
                ->where('user_id', $user->id)
                ->where('role', WorkspaceRole::Owner))
            ->orderBy('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->get();

        $soleOwned = $owned->filter(fn (Workspace $team): bool => ! WorkspaceMember::query()
            ->where('workspace_id', $team->id)
            ->where('role', WorkspaceRole::Owner)
            ->where('user_id', '!=', $user->id)
            ->exists())->values();

        $withProjects = $soleOwned->filter(fn (Workspace $team): bool => $team->projects()->exists()
            || $team->databases()->holdingWorkspace()->exists()
            || $team->buckets()->holdingWorkspace()->exists()
            || $team->valkeys()->holdingWorkspace()->exists()
            // A host keeps its classes (ADR-026), as DeleteTeamWorkspaceAction does.
            || Classroom::query()->where('host_workspace_id', $team->id)->exists());

        if ($withProjects->isNotEmpty()) {
            throw new LastWorkspaceOwnerException($withProjects->values(), accountDeletion: true);
        }

        return $soleOwned;
    }

    /**
     * A class always keeps a teacher (ADR-026): the last teacher of a class
     * that is not purged hands it over, or deletes it, first. With $lock the
     * hosts and then the classes are locked, the order removing staff and
     * leaving a team keep, so two teachers deleting their accounts or leaving
     * at the same moment cannot both go.
     */
    private function assertNoClassLeftWithoutTeacher(User $user, bool $lock): void
    {
        $orphaned = $this->classroomStaff->classroomsLeftWithoutTeacherBy($user, $lock);

        if ($orphaned !== []) {
            throw new ClassroomLastTeacherException($orphaned, accountDeletion: true);
        }
    }

    /**
     * Class seats the account owns, in ID order (ADR-026).
     *
     * @return list<string>
     */
    private function ownedClassSeatIds(User $user): array
    {
        /** @var list<string> */
        return Workspace::query()
            ->where('type', WorkspaceType::ClassSeat)
            ->whereIn('id', WorkspaceMember::query()
                ->select('workspace_id')
                ->where('user_id', $user->id)
                ->where('role', WorkspaceRole::Owner))
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    /**
     * The account's enrollments end with it: the student number, the name
     * and address from a CSV roster, and the links to the account and its
     * seat are cleared, and the row stays for
     * the class's counts (ADR-026).
     *
     * @param  list<string>  $seatIds
     */
    private function endEnrollments(User $user, array $seatIds): void
    {
        ClassroomEnrollment::query()
            ->where('user_id', $user->id)
            ->with('classroom')
            ->orderBy('id')
            ->get()
            ->each(function (ClassroomEnrollment $enrollment) use ($user): void {
                $enrollment->update([
                    'status' => ClassroomEnrollmentStatus::Ended,
                    'student_number' => null,
                    'invited_name' => null,
                    'invited_email' => null,
                    'user_id' => null,
                    'seat_workspace_id' => null,
                ]);

                if ($enrollment->classroom !== null) {
                    ClassroomAudit::record($user, 'classroom.enrollment_ended', $enrollment->classroom, [
                        'enrollment_id' => $enrollment->id,
                        'reason' => 'account_deleted',
                    ]);
                }
            });

        Workspace::query()->whereKey($seatIds)->get()
            ->each(fn (Workspace $seat) => WorkspaceAudit::record($user, 'workspace.deleted', $seat, ['reason' => 'account_deleted', 'type' => WorkspaceType::ClassSeat->value]));
    }

    private function sendConfirmation(string $email): void
    {
        if (! config('sakala.email_delivery_enabled')) {
            return;
        }

        try {
            Notification::route('mail', $email)->notify(new AccountDeletedNotification);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
