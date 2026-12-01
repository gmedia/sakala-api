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
 * link lasts, how long a class may run, how many classes and
 * participants a host may have, and how many containers and builds the
 * seats of one class may use together.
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

    /**
     * Running containers of all seats of one class together, when neither
     * the host profile nor the installation says (decision 5 of 30 November
     * 2026): a production node runs about 5 containers for everyone, so a
     * class takes at most 3 of them.
     */
    public const DEFAULT_MAX_ACTIVE_CONTAINERS = 3;

    /**
     * Builds of all seats of one class per rolling hour, likewise (decision
     * 5): about a third of what a node with one build slot finishes in an
     * hour when a build takes a minute, so other accounts still build.
     */
    public const DEFAULT_MAX_BUILDS_PER_HOUR = 20;

    /** A seat is named `<class> · Kursi <n>`, never after its participant. */
    public const SEAT_NAME_SEPARATOR = ' · ';

    public const SEAT_NAME_PREFIX = 'Kursi ';

    /** workspaces.name holds 100 characters. */
    public const SEAT_NAME_MAX_LENGTH = 100;

    /** Days a class invitation from a CSV roster stays valid (decision 7). */
    public const INVITATION_TTL_DAYS = 14;

    /** Days an expired invitation is kept, shown as expired, before classrooms:prune-invitations deletes it with its address and student number. */
    public const INVITATION_RETENTION_DAYS = 30;

    /** Days before `ends_at` participants are told the class ends (decision 10). */
    public const END_REMINDER_DAYS = 7;

    /** Days before `purge_at` of the first purge reminder (decision 10). */
    public const PURGE_FIRST_REMINDER_DAYS = 14;

    /** Days before `purge_at` of the last purge reminder (decision 10). */
    public const PURGE_LAST_REMINDER_DAYS = 3;

    /** Days a removed participant keeps their seat, asleep, to move projects out (design section 8). */
    public const REMOVED_SEAT_RETENTION_DAYS = 14;

    /** Rows of one CSV roster, header excluded. */
    public const ROSTER_MAX_ROWS = 200;

    /** Size of one CSV roster file, in kilobytes. */
    public const ROSTER_MAX_KILOBYTES = 256;

    /** A name on a CSV row. */
    public const INVITED_NAME_MAX_LENGTH = 120;

    /**
     * What a name on a CSV row may not hold: control characters (line breaks
     * and tabs included), invisible format characters (Unicode Cf, which
     * holds the bidirectional overrides and isolates that can reorder what
     * the teacher reads), and the line and paragraph separators.
     */
    public const INVITED_NAME_FORBIDDEN_PATTERN = '/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u';

    /** An address on a CSV row (RFC 5321 path limit, and the column). */
    public const INVITED_EMAIL_MAX_LENGTH = 254;

    /** Invitation emails per day for the whole installation, so a burst cannot use up the quota password resets share. */
    public const DEFAULT_INVITATION_EMAILS_PER_DAY = 300;

    /** Invitation emails per class per day. */
    public const DEFAULT_INVITATION_EMAILS_PER_CLASS_PER_DAY = 200;

    /** Invitation emails one address may receive per day, so resending cannot flood one mailbox. */
    public const DEFAULT_INVITATION_EMAILS_PER_ADDRESS_PER_DAY = 3;

    /** A class link or invitation token: JOIN_TOKEN_BYTES random bytes in base64url, without padding. */
    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::JOIN_TOKEN_BYTES)), '+/', '-_'), '=');
    }

    public static function enabled(): bool
    {
        return config('sakala.learn.enabled') === true;
    }

    /** SAKALA_CLASSROOM_PURGE_PAUSED: classrooms:sweep deletes no seat while true. */
    public static function purgePaused(): bool
    {
        return config('sakala.learn.purge_paused') === true;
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

    /**
     * Places taken in a class: active participants and invitations that still
     * work. The caller holds the class row lock when it matters.
     */
    public function heldPlacesIn(Classroom $classroom): int
    {
        return ClassroomEnrollment::query()
            ->where('classroom_id', $classroom->id)
            ->holdingPlace()
            ->count();
    }

    /** Active participants and live invitations allowed in each class of this host. */
    public function maxParticipantsFor(Workspace $host): int
    {
        return max(0, $this->profileOf($host)->max_classroom_participants
            ?? self::configuredOr('sakala.learn.default_max_participants', self::DEFAULT_MAX_PARTICIPANTS));
    }

    /**
     * Running containers all seats of one class of this host may hold
     * together (ADR-026 §4). 0 lets no seat container run, like
     * `max_active_containers`.
     */
    public function maxActiveContainersFor(Workspace $host): int
    {
        return max(0, $this->profileOf($host)->max_classroom_active_containers
            ?? self::configuredOr('sakala.learn.default_max_active_containers', self::DEFAULT_MAX_ACTIVE_CONTAINERS));
    }

    /**
     * Builds all seats of one class of this host may start in the rolling
     * hour; null means no class limit. 0 turns it off, like
     * `max_builds_per_hour`.
     */
    public function maxBuildsPerHourFor(Workspace $host): ?int
    {
        $limit = $this->profileOf($host)->max_classroom_builds_per_hour
            ?? self::configuredOr('sakala.learn.default_max_builds_per_hour', self::DEFAULT_MAX_BUILDS_PER_HOUR);

        return $limit > 0 ? $limit : null;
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

    public function invitationEmailsPerDay(): int
    {
        return self::configuredOr('sakala.learn.invitation_emails_per_day', self::DEFAULT_INVITATION_EMAILS_PER_DAY);
    }

    public function invitationEmailsPerClassPerDay(): int
    {
        return self::configuredOr('sakala.learn.invitation_emails_per_class_per_day', self::DEFAULT_INVITATION_EMAILS_PER_CLASS_PER_DAY);
    }

    public function invitationEmailsPerAddressPerDay(): int
    {
        return self::configuredOr('sakala.learn.invitation_emails_per_address_per_day', self::DEFAULT_INVITATION_EMAILS_PER_ADDRESS_PER_DAY);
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
