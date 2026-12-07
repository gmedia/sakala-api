<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Enums\ClassroomEnrollmentStatus;
use App\Exceptions\Classroom\ClassroomAccountUnverifiedException;
use App\Exceptions\Classroom\ClassroomAlreadyJoinedException;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Exceptions\Classroom\ClassroomFullException;
use App\Exceptions\Classroom\ClassroomRuleException;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Services\Learn\ClassroomRules;

/**
 * Whether an account may join a class now, in the order joining checks it.
 * ShowClassroomInviteAction asks without a lock to tell the Console;
 * JoinClassroomAction asks again under the class row lock and throws.
 */
final class ClassroomJoinRules
{
    public function __construct(
        private readonly ClassroomRules $rules,
    ) {}

    /**
     * @param  bool  $holdsPlace  The account accepts an invitation that already holds its place, so the
     *                            participant limit is not counted again.
     */
    public function refusal(User $user, Classroom $classroom, bool $holdsPlace = false): ?ClassroomRuleException
    {
        if (! $user->hasVerifiedEmail()) {
            return new ClassroomAccountUnverifiedException;
        }

        if (! $classroom->acceptsParticipants()) {
            return new ClassroomArchivedException;
        }

        $existing = $this->activeEnrollmentOf($user, $classroom);

        if ($existing !== null) {
            return new ClassroomAlreadyJoinedException($classroom->id, $existing->seat_workspace_id);
        }

        if ($holdsPlace) {
            return null;
        }

        // Live invitations hold their places: a link cannot take a place a
        // CSV row was promised.
        $limit = $this->rules->maxParticipantsFor($classroom->host()->firstOrFail());

        if ($this->rules->heldPlacesIn($classroom) >= $limit) {
            return ClassroomFullException::forJoin($limit);
        }

        return null;
    }

    public function activeEnrollmentOf(User $user, Classroom $classroom): ?ClassroomEnrollment
    {
        return ClassroomEnrollment::query()
            ->where('classroom_id', $classroom->id)
            ->where('user_id', $user->id)
            ->where('status', ClassroomEnrollmentStatus::Active)
            ->first();
    }
}
