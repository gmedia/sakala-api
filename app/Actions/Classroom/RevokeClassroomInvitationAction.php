<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Support\Facades\DB;

/**
 * Takes back an invitation not yet accepted (ADR-026): the row goes with its
 * name, address, and student number, its token stops working, and its place
 * is free again. Under the class row lock, so an acceptance running at the
 * same moment either finishes first (and this answers 404) or finds the
 * token gone (CLASSROOM_INVITE_INVALID).
 */
final class RevokeClassroomInvitationAction
{
    public function handle(User $actor, Classroom $classroom, ClassroomEnrollment $invitation): void
    {
        DB::transaction(function () use ($actor, $classroom, $invitation): void {
            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            /** @var ClassroomEnrollment $row */
            $row = $locked->invitations()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();

            ClassroomAudit::record($actor, 'classroom.invitation_revoked', $locked, ['enrollment_id' => $row->id]);

            $row->delete();
        });
    }
}
