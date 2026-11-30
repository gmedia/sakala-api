<?php

declare(strict_types=1);

namespace App\Services\Institution;

use App\Actions\Workspace\CreatePersonalWorkspaceAction;
use App\Enums\LimitProfileGrant;
use App\Enums\LimitProfileSource;
use App\Models\InstitutionVerification;
use App\Models\LimitProfile;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Workspace\WorkspaceAudit;

/**
 * Attaches and detaches the "Kampus terverifikasi" limit profile (ADR-025).
 * Only ever on the account's personal workspace, found through
 * `personal_user_id`, so a team is never touched. An admin's profile always
 * wins: a workspace whose profile came from an admin is left alone, and only
 * a profile with source `institution` is ever detached here.
 *
 * Callers run inside a transaction. Lock order everywhere: the user row, the
 * claim, the workspace, then the profile, the same order
 * AssignLimitProfileAction uses (workspace, then profile).
 */
final class CampusProfileGrant
{
    public function __construct(
        private readonly CreatePersonalWorkspaceAction $personalWorkspace,
    ) {}

    /** The campus profile, if an operator installed it (`institutions:install-campus-profile`). */
    public function profile(): ?LimitProfile
    {
        return LimitProfile::forGrant(LimitProfileGrant::CampusEmail);
    }

    /** The user's personal workspace, row locked. */
    public function lockPersonalWorkspace(User $user): Workspace
    {
        $workspace = $this->personalWorkspace->handle($user);

        /** @var Workspace */
        return Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Attaches the profile to the locked personal workspace unless an admin's
     * profile is there. Returns whether the campus profile applies now.
     */
    public function apply(Workspace $locked, LimitProfile $profile): bool
    {
        // Any profile a verification did not attach counts as an admin's,
        // also one written without a source.
        if ($locked->limit_profile_id !== null && $locked->limit_profile_source !== LimitProfileSource::Institution) {
            return false;
        }

        if ($locked->limit_profile_id === $profile->id) {
            return true;
        }

        $this->change($locked, $profile, LimitProfileSource::Institution);

        return true;
    }

    /**
     * Detaches the campus profile from the locked personal workspace when it
     * was attached by a verification. Returns whether anything changed.
     */
    public function release(Workspace $locked): bool
    {
        if ($locked->limit_profile_source !== LimitProfileSource::Institution) {
            return false;
        }

        $this->change($locked, null, null);

        return true;
    }

    /**
     * The profile an admin's "no profile" falls back to: the campus profile
     * when the personal workspace's account holds an active claim. Null for a
     * team and for everyone else.
     */
    public function fallbackFor(Workspace $workspace): ?LimitProfile
    {
        if (! $workspace->isPersonal() || $workspace->personal_user_id === null) {
            return null;
        }

        $active = InstitutionVerification::query()
            ->where('user_id', $workspace->personal_user_id)
            ->active()
            ->exists();

        return $active ? $this->profile() : null;
    }

    /** Whether the campus profile applies to the workspace now. */
    public static function applies(Workspace $workspace): bool
    {
        return $workspace->limit_profile_source === LimitProfileSource::Institution && $workspace->limit_profile_id !== null;
    }

    private function change(Workspace $locked, ?LimitProfile $profile, ?LimitProfileSource $source): void
    {
        $previous = $locked->limit_profile_id;
        $locked->update(['limit_profile_id' => $profile?->id, 'limit_profile_source' => $source]);

        WorkspaceAudit::record(null, 'workspace.limit_profile_changed', $locked, [
            'from_limit_profile_id' => $previous,
            'to_limit_profile_id' => $profile?->id,
            'source' => LimitProfileSource::Institution->value,
        ]);
    }
}
