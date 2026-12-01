<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Enums\ClassroomEnrollmentStatus;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Services\Learn\ClassroomRules;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Support\Facades\DB;

/**
 * Deletes class invitations that expired more than
 * ClassroomRules::INVITATION_RETENTION_DAYS days ago, with the name,
 * address, and student number they carry (ADR-026, design section 5).
 * Until then an expired invitation stays on the roster as `expired`, so the
 * teacher can send it again. Runs whatever SAKALA_LEARN_ENABLED says: it only
 * deletes personal data past its retention. Each class is handled under its
 * row lock, the lock resending and accepting take, so a row sent again
 * meanwhile is not deleted. Safe to run again.
 */
final class PruneExpiredClassroomInvitationsAction
{
    public function handle(): int
    {
        $cutoff = now()->subDays(ClassroomRules::INVITATION_RETENTION_DAYS);
        $pruned = 0;

        $classroomIds = ClassroomEnrollment::query()
            ->where('status', ClassroomEnrollmentStatus::Invited)
            ->where('invite_expires_at', '<', $cutoff)
            ->distinct()
            ->orderBy('classroom_id')
            ->pluck('classroom_id');

        foreach ($classroomIds as $classroomId) {
            $pruned += DB::transaction(function () use ($classroomId, $cutoff): int {
                $classroom = Classroom::query()->whereKey($classroomId)->lockForUpdate()->first();

                if ($classroom === null) {
                    return 0;
                }

                $count = ClassroomEnrollment::query()
                    ->where('classroom_id', $classroom->id)
                    ->where('status', ClassroomEnrollmentStatus::Invited)
                    ->where('invite_expires_at', '<', $cutoff)
                    ->delete();

                if ($count > 0) {
                    ClassroomAudit::record(null, 'classroom.invitations_pruned', $classroom, ['count' => $count]);
                }

                return $count;
            });
        }

        return $pruned;
    }
}
