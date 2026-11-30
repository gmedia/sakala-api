<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Models\Classroom;
use App\Models\User;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Support\Facades\DB;

/**
 * Stops the class link at once. Without a link this changes nothing, so the
 * request can be repeated.
 */
final class RevokeClassroomJoinLinkAction
{
    public function handle(User $actor, Classroom $classroom): void
    {
        DB::transaction(function () use ($actor, $classroom): void {
            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            if ($locked->join_token_hash === null) {
                return;
            }

            $locked->update(['join_token_hash' => null, 'join_token_encrypted' => null, 'join_expires_at' => null]);

            ClassroomAudit::record($actor, 'classroom.join_link_revoked', $locked);
        });
    }
}
