<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Exceptions\Classroom\ClassroomInviteInvalidException;
use App\Models\Classroom;
use App\Services\Learn\ClassroomRules;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds a class from the token of its link. A wrong, replaced, revoked, or
 * expired token all answer CLASSROOM_INVITE_INVALID, so trying tokens learns
 * nothing about which ones ever existed. Lookups go through the hash, never
 * the token.
 */
final class ClassroomJoinLinks
{
    public static function find(string $token): Classroom
    {
        /** @var Classroom|null $classroom */
        $classroom = self::matching($token)?->first();

        return $classroom ?? throw new ClassroomInviteInvalidException;
    }

    /** The same as find(), with the class row locked for the caller's transaction. */
    public static function lock(string $token): Classroom
    {
        /** @var Classroom|null $classroom */
        $classroom = self::matching($token)?->lockForUpdate()->first();

        return $classroom ?? throw new ClassroomInviteInvalidException;
    }

    /** @return Builder<Classroom>|null */
    private static function matching(string $token): ?Builder
    {
        if ($token === '' || strlen($token) > ClassroomRules::JOIN_TOKEN_MAX_LENGTH) {
            return null;
        }

        return Classroom::query()
            ->where('join_token_hash', Classroom::hashToken($token))
            ->where('join_expires_at', '>', now());
    }
}
