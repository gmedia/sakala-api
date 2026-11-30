<?php

declare(strict_types=1);

namespace App\Actions\Workspace;

use App\Enums\LimitProfileSource;
use App\Models\LimitProfile;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Institution\CampusProfileGrant;
use App\Services\Learn\ClassroomRules;
use App\Support\Workspace\WorkspaceAudit;
use Illuminate\Support\Facades\DB;

/**
 * Attaches a limit profile to a workspace as an admin's choice (source
 * `admin`), or detaches it with null. Detaching falls back to the campus
 * profile (source `institution`) when the workspace is the personal one of an
 * account with an active campus verification (ADR-025); otherwise the
 * workspace runs under the default for its type. Limits already reached are
 * not undone: a lower limit only stops new projects and deployments. The admin
 * API calls this; nothing in the app API can.
 */
final class AssignLimitProfileAction
{
    public function __construct(
        private readonly CampusProfileGrant $campus,
        private readonly ClassroomRules $classrooms,
    ) {}

    public function handle(?User $actor, Workspace $workspace, ?LimitProfile $profile, ?string $reason = null): Workspace
    {
        return DB::transaction(function () use ($actor, $workspace, $profile, $reason): Workspace {
            $locked = WorkspaceOwnership::lock($workspace);
            $source = $profile === null ? null : LimitProfileSource::Admin;

            if ($profile === null && ($fallback = $this->campus->fallbackFor($locked)) !== null) {
                $profile = $fallback;
                $source = LimitProfileSource::Institution;
            }

            // A class seat falls back to its class's seat profile, and
            // without one to the class seat defaults, never the team ones
            // (ADR-026).
            if ($profile === null && $locked->isClassSeat() && ($fallback = $this->classrooms->seatProfileForSeat($locked)) !== null) {
                $profile = $fallback;
                $source = LimitProfileSource::Classroom;
            }

            // Shares the row lock that deleting a profile takes, so a profile
            // cannot be attached while it is being deleted.
            if ($profile !== null) {
                LimitProfile::query()->whereKey($profile->id)->sharedLock()->firstOrFail();
            }
            $previous = $locked->limit_profile_id;
            $previousSource = $locked->limit_profile_source;

            if ($previous !== $profile?->id || $previousSource !== $source) {
                $locked->update(['limit_profile_id' => $profile?->id, 'limit_profile_source' => $source]);

                WorkspaceAudit::record($actor, 'workspace.limit_profile_changed', $locked, [
                    'from_limit_profile_id' => $previous,
                    'to_limit_profile_id' => $profile?->id,
                    'source' => $source?->value,
                    ...($reason === null ? [] : ['reason' => $reason]),
                ]);
            }

            return $locked->refresh();
        });
    }
}
