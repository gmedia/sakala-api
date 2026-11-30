<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Enums\ClassroomStatus;
use App\Enums\WorkspaceType;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\LimitProfile;
use App\Models\Workspace;

/**
 * The fixed rules and the host limits of Sakala Learn (ADR-026, decisions of
 * 30 November 2026). This is the only place that decides how long a class
 * link lasts, how long a class may run, and how many classes and
 * participants a host may have.
 */
final class ClassroomRules
{
    /** Days a class link stays valid. */
    public const JOIN_LINK_TTL_DAYS = 14;

    /** Random bytes in a class link token (43 characters of base64url). */
    public const JOIN_TOKEN_BYTES = 32;

    /** Longest token the API reads from a link; anything longer is not one of ours. */
    public const JOIN_TOKEN_MAX_LENGTH = 128;

    /** Route constraint of `{token}`: base64url characters, up to JOIN_TOKEN_MAX_LENGTH. */
    public const JOIN_TOKEN_ROUTE_PATTERN = '[A-Za-z0-9_-]{1,'.self::JOIN_TOKEN_MAX_LENGTH.'}';

    /** Days a class's data is kept after it ends, when the teacher does not choose. */
    public const DEFAULT_ARCHIVE_DAYS = 30;

    public const MIN_ARCHIVE_DAYS = 7;

    public const MAX_ARCHIVE_DAYS = 90;

    /** Longest a class may run, from now to `ends_at`. */
    public const MAX_DURATION_DAYS = 366;

    public const NAME_MAX_LENGTH = 120;

    /** Student number (NIM): letters, digits, dots, and hyphens. */
    public const STUDENT_NUMBER_MAX_LENGTH = 32;

    public const STUDENT_NUMBER_PATTERN = '/^[A-Za-z0-9.\-]+$/';

    /** Classes a team may hold when neither its profile nor the installation says: hosts are opened one by one. */
    public const DEFAULT_MAX_CLASSROOMS = 0;

    /** Participants per class when neither the host profile nor the installation says: the pilot size. */
    public const DEFAULT_MAX_PARTICIPANTS = 10;

    /** A seat is named `<class> · Kursi <n>`, never after its participant. */
    public const SEAT_NAME_SEPARATOR = ' · ';

    public const SEAT_NAME_PREFIX = 'Kursi ';

    /** workspaces.name holds 100 characters. */
    public const SEAT_NAME_MAX_LENGTH = 100;

    public static function enabled(): bool
    {
        return config('sakala.learn.enabled') === true;
    }

    /**
     * Classes the workspace may hold, active and archived. Only a team hosts
     * classes: a personal workspace or a class seat may hold none.
     */
    public function maxClassroomsFor(Workspace $host): int
    {
        if ($host->type !== WorkspaceType::Team) {
            return 0;
        }

        return max(0, $this->profileOf($host)->max_classrooms
            ?? self::configuredOr('sakala.learn.default_max_classrooms', self::DEFAULT_MAX_CLASSROOMS));
    }

    /** Classes that count towards maxClassroomsFor(). */
    public function heldClassroomsIn(Workspace $host): int
    {
        return Classroom::query()
            ->where('host_workspace_id', $host->id)
            ->whereIn('status', ClassroomStatus::heldValues())
            ->count();
    }

    /** Active participants allowed in each class of this host. */
    public function maxParticipantsFor(Workspace $host): int
    {
        return max(0, $this->profileOf($host)->max_classroom_participants
            ?? self::configuredOr('sakala.learn.default_max_participants', self::DEFAULT_MAX_PARTICIPANTS));
    }

    /** The profile a new class seat of this host gets, or null for the class seat defaults. */
    public function seatProfileFor(Workspace $host): ?LimitProfile
    {
        $id = $this->profileOf($host)?->classroom_seat_limit_profile_id;

        return $id === null ? null : LimitProfile::query()->find($id);
    }

    /**
     * The seat profile of the class a class seat belongs to, or null when the
     * workspace is not a seat or its class's host has none.
     */
    public function seatProfileForSeat(Workspace $seat): ?LimitProfile
    {
        if (! $seat->isClassSeat()) {
            return null;
        }

        $host = ClassroomEnrollment::query()
            ->where('seat_workspace_id', $seat->id)
            ->with('classroom.host.limitProfile')
            ->first()?->classroom?->host;

        return $host === null ? null : $this->seatProfileFor($host);
    }

    private function profileOf(Workspace $host): ?LimitProfile
    {
        return $host->limit_profile_id === null ? null : $host->limitProfile;
    }

    /** An unset or empty variable means "use the fallback", never 0. */
    private static function configuredOr(string $key, int $fallback): int
    {
        $value = config($key);

        return filled($value) ? (int) $value : $fallback;
    }
}
