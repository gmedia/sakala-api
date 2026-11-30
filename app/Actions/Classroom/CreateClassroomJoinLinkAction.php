<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Data\Classroom\ClassroomJoinLinkData;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Models\Classroom;
use App\Models\User;
use App\Services\Learn\ClassroomRules;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Support\Facades\DB;

/**
 * Makes a new class link for ClassroomRules::JOIN_LINK_TTL_DAYS days. A class
 * has one link: making another replaces it, and the old one stops working at
 * once. The token is 32 random bytes in base64url; the class keeps its
 * SHA-256 hash for the lookup and the token encrypted with APP_KEY, so its
 * teachers can read it again (ShowClassroomJoinLinkAction).
 */
final class CreateClassroomJoinLinkAction
{
    /**
     * @throws ClassroomArchivedException
     */
    public function handle(User $actor, Classroom $classroom): ClassroomJoinLinkData
    {
        $token = rtrim(strtr(base64_encode(random_bytes(ClassroomRules::JOIN_TOKEN_BYTES)), '+/', '-_'), '=');

        return DB::transaction(function () use ($actor, $classroom, $token): ClassroomJoinLinkData {
            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            if (! $locked->acceptsParticipants()) {
                throw new ClassroomArchivedException;
            }

            $replaced = $locked->hasActiveJoinLink();
            $expiresAt = now()->toImmutable()->addDays(ClassroomRules::JOIN_LINK_TTL_DAYS);

            $locked->update([
                'join_token_hash' => Classroom::hashToken($token),
                'join_token_encrypted' => $token,
                'join_expires_at' => $expiresAt,
            ]);

            ClassroomAudit::record($actor, 'classroom.join_link_created', $locked, ['replaced' => $replaced]);

            return new ClassroomJoinLinkData($locked->id, $token, $expiresAt);
        });
    }
}
