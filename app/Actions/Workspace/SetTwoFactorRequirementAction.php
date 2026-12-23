<?php

declare(strict_types=1);

namespace App\Actions\Workspace;

use App\Enums\WorkspaceRole;
use App\Exceptions\TwoFactor\TwoFactorNeededToRequireException;
use App\Exceptions\TwoFactor\TwoFactorUnavailableException;
use App\Exceptions\TwoFactor\WorkspaceTwoFactorRequiredException;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Notifications\Workspace\TwoFactorRequiredNotification;
use App\Services\Auth\SessionGeneration;
use App\Services\Auth\TwoFactorPolicy;
use App\Support\Workspace\WorkspaceAudit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An owner starts or stops requiring two-factor authentication of a team's
 * members. It counts from the commit on: Workspace::authorizedRoleOf() reads
 * it on every request, and members without a second factor keep their place
 * but cannot use the team until they enrol. The others are told, in the app
 * always and by email when they have to do something.
 *
 * Locks the actor, then the workspace, the order every path keeps. The actor's
 * lock is the one DisableTwoFactorAction takes, so an owner cannot turn the
 * factor off in another tab while requiring it here.
 */
final class SetTwoFactorRequirementAction
{
    public const string ENABLED = 'workspace.two_factor_requirement_enabled';

    public const string DISABLED = 'workspace.two_factor_requirement_disabled';

    /** Turning it off and on again emails the same member of the same team once in this time. */
    private const int EMAIL_INTERVAL_SECONDS = 3600;

    /**
     * @param  User  $actor  the instance the guard signed the request in with, not a re-read one
     *
     * @throws AuthenticationException when the actor's sessions ended meanwhile
     * @throws AuthorizationException when the actor is no longer an owner
     * @throws WorkspaceTwoFactorRequiredException
     * @throws TwoFactorUnavailableException
     * @throws TwoFactorNeededToRequireException
     */
    public function handle(User $actor, Workspace $workspace, bool $required): void
    {
        WorkspaceOwnership::ensureTeam($workspace);

        $turnedOn = DB::transaction(function () use ($actor, $workspace, $required): bool {
            $account = SessionGeneration::lockAccount($actor);
            $locked = WorkspaceOwnership::lock($workspace);

            // The request checked this too; under the lock it cannot be stale.
            if ($locked->authorizedRoleOf($account) !== WorkspaceRole::Owner) {
                throw new AuthorizationException;
            }

            if (($locked->two_factor_required_at !== null) === $required) {
                return false;
            }

            if ($required) {
                $this->ensureCanRequire($account);
            }

            $locked->forceFill(['two_factor_required_at' => $required ? now() : null])->save();
            WorkspaceAudit::record($account, $required ? self::ENABLED : self::DISABLED, $locked);

            return $required;
        });

        if ($turnedOn) {
            $this->tellMembers($actor, $workspace);
        }
    }

    private function ensureCanRequire(User $account): void
    {
        if (! TwoFactorPolicy::enabled()) {
            throw new TwoFactorUnavailableException;
        }

        if (! $account->hasTwoFactorEnabled()) {
            throw new TwoFactorNeededToRequireException;
        }
    }

    /** After the commit. A problem here is reported, never raised: the requirement already counts. */
    private function tellMembers(User $actor, Workspace $workspace): void
    {
        try {
            $others = fn () => $workspace->members()->where('user_id', '!=', $actor->id)->with('user')->orderBy('id');
            /** @var Collection<int, WorkspaceMember> $members */
            $members = $others()->get();
            $shutOut = $others()->awaitingTwoFactor()->pluck('user_id')->all();
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        foreach ($members as $member) {
            try {
                $mustEnrol = in_array($member->user_id, $shutOut, true);

                $member->user->notify(new TwoFactorRequiredNotification(
                    workspaceId: $workspace->id,
                    workspaceName: $workspace->name,
                    ownerName: $actor->name,
                    mustEnrol: $mustEnrol,
                    byEmail: $mustEnrol && Cache::add("workspace-two-factor-required-email:{$workspace->id}:{$member->user_id}", true, self::EMAIL_INTERVAL_SECONDS),
                ));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
