<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Enums\ClassroomEnrollmentStatus;
use App\Exceptions\Classroom\ClassroomInviteInvalidException;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Services\Learn\ClassroomRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Finds a CSV roster invitation from the token in its email (ADR-026). Same
 * rules as ClassroomJoinLinks: the lookup goes through the hash, and a wrong,
 * replaced, revoked, accepted, or expired token is the same
 * CLASSROOM_INVITE_INVALID, which the caller raises when the token is not a
 * class link either.
 */
final class ClassroomInvitations
{
    /** The invitation behind $token, or null when it is not a live invitation token. */
    public static function find(string $token): ?ClassroomEnrollment
    {
        /** @var ClassroomEnrollment|null */
        return self::matching($token)?->first();
    }

    /**
     * The same as find(), with the row locked, inside a class whose row the
     * caller already holds. A row revoked, resent, or accepted meanwhile is
     * CLASSROOM_INVITE_INVALID.
     */
    public static function lock(string $token, Classroom $classroom): ClassroomEnrollment
    {
        /** @var ClassroomEnrollment|null $invitation */
        $invitation = self::matching($token)?->where('classroom_id', $classroom->id)->lockForUpdate()->first();

        return $invitation ?? throw new ClassroomInviteInvalidException;
    }

    /**
     * The live invitation of the class sent to the address $user signs in
     * with, locked, or null. The caller holds the class row lock and has
     * checked that the address is verified.
     */
    public static function liveFor(Classroom $classroom, User $user): ?ClassroomEnrollment
    {
        /** @var ClassroomEnrollment|null */
        return ClassroomEnrollment::query()
            ->where('classroom_id', $classroom->id)
            ->where('status', ClassroomEnrollmentStatus::Invited)
            ->where('invite_expires_at', '>', now())
            ->where('invited_email', Str::lower(trim($user->email)))
            ->lockForUpdate()
            ->first();
    }

    /** @return Builder<ClassroomEnrollment>|null */
    private static function matching(string $token): ?Builder
    {
        if ($token === '' || Str::length($token) > ClassroomRules::JOIN_TOKEN_MAX_LENGTH) {
            return null;
        }

        return ClassroomEnrollment::query()
            ->where('invite_token_hash', Classroom::hashToken($token))
            ->where('status', ClassroomEnrollmentStatus::Invited)
            ->where('invite_expires_at', '>', now());
    }
}
