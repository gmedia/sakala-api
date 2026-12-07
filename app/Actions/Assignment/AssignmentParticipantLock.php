<?php

declare(strict_types=1);

namespace App\Actions\Assignment;

use App\Enums\ClassroomEnrollmentStatus;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The lock a participant's own writes on an assignment take: their
 * enrollment row, FOR UPDATE. Linking and submitting of one participant run
 * one after the other, so two clicks cannot leave half of each. In the Learn
 * lock order (users, workspaces, classrooms, limit_profiles) enrollment rows
 * come after classrooms, as when an invitation is accepted; nothing here
 * locks a class, so it cannot wait on a path that holds an enrollment and
 * wants a class.
 */
final class AssignmentParticipantLock
{
    /**
     * @throws ClassroomArchivedException when the class has ended
     * @throws AuthorizationException when the caller stopped being a participant
     */
    public static function enrollment(User $user, Assignment $assignment): ClassroomEnrollment
    {
        /** @var Classroom $classroom */
        $classroom = Classroom::query()->whereKey($assignment->classroom_id)->firstOrFail();

        if (! $classroom->acceptsParticipants()) {
            throw new ClassroomArchivedException;
        }

        $enrollment = ClassroomEnrollment::query()
            ->where('classroom_id', $classroom->id)
            ->where('user_id', $user->id)
            ->where('status', ClassroomEnrollmentStatus::Active)
            ->whereNotNull('seat_workspace_id')
            ->lockForUpdate()
            ->first();

        if ($enrollment === null) {
            throw new AuthorizationException;
        }

        return $enrollment;
    }
}
