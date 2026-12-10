<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Enums\ClassroomEnrollmentSource;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\LimitProfileSource;
use App\Enums\WorkspaceRole;
use App\Enums\WorkspaceType;
use App\Exceptions\Classroom\ClassroomAccountUnverifiedException;
use App\Exceptions\Classroom\ClassroomAlreadyJoinedException;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Exceptions\Classroom\ClassroomFullException;
use App\Exceptions\Classroom\ClassroomInviteInvalidException;
use App\Exceptions\Classroom\ClassroomParticipantRemovedException;
use App\Exceptions\Classroom\ClassroomStaffChangedException;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\ClassroomStaff;
use App\Models\LimitProfile;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Learn\ClassroomRules;
use App\Services\Learn\ClassroomStaffAccess;
use App\Support\Learn\ClassroomAudit;
use App\Support\Workspace\WorkspaceAudit;
use App\Support\Workspace\WorkspaceSlugGenerator;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Joins a class through its link or accepts a CSV roster invitation (ADR-026):
 * an active enrollment and the participant's class seat, in one transaction.
 * The token decides which: a class link token makes a new enrollment
 * (`source = link`), an invitation token turns its `invited` row `active`
 * (`source = csv`). Joining through the link with a verified account email
 * that a live invitation of the class was sent to uses that invitation
 * instead (exact lower-cased match; `+tag` or Gmail dot variants are other
 * addresses). An invitation may be accepted by an account with any
 * address: the token proves access to the mailbox it was sent to, and the
 * teacher sees which account took the row (design section 5).
 *
 * The seat is a workspace of type `class_seat` owned by the participant,
 * with every staff member of the class as `viewer`, under the host's class
 * seat profile (source `classroom`). Staff therefore read the seat's
 * projects, deployments, and logs through the existing policies and never a
 * secret value or a credential; other participants cannot see it at all.
 *
 * Everything is decided under the class row lock, taken through the token so
 * a link replaced or revoked meanwhile answers CLASSROOM_INVITE_INVALID: two
 * joins cannot both take the last place, the same account cannot join twice,
 * and a settings change is seen whole. An invitation already holds its
 * place, so accepting one never counts the limit again. Only staff who still
 * qualify through the host become viewers (ClassroomStaffAccess). Lock order:
 * users (FOR KEY SHARE), the class, the invitation row, then the seat profile
 * (shared, as attaching a profile does); a deadlock is retried, and so is a
 * staff member added between the user locks and the class lock. The partial
 * unique index on active enrollments is the last line.
 */
final class JoinClassroomAction
{
    private const MAX_ATTEMPTS = 5;

    private const ENROLLMENT_UNIQUE_INDEX = 'classroom_enrollments_active_user_unique';

    /** Attempts of one join transaction; a deadlock (40P01) or serialization failure is retried. */
    private const TRANSACTION_ATTEMPTS = 3;

    /** PostgreSQL row lock that only conflicts with deleting the row or changing its key. Ignored on SQLite. */
    private const KEY_SHARE = 'for key share';

    public function __construct(
        private readonly ClassroomRules $rules,
        private readonly ClassroomJoinRules $joinRules,
        private readonly WorkspaceSlugGenerator $slugs,
        private readonly ClassroomStaffAccess $staffAccess,
    ) {}

    /**
     * @throws ClassroomAccountUnverifiedException
     * @throws ClassroomInviteInvalidException
     * @throws ClassroomArchivedException
     * @throws ClassroomAlreadyJoinedException
     * @throws ClassroomFullException
     * @throws ClassroomParticipantRemovedException when a removed participant uses the class link
     */
    public function handle(User $user, string $token, ?string $studentNumber): ClassroomEnrollment
    {
        // Before the token, so an unverified account learns nothing about it.
        if (! $user->hasVerifiedEmail()) {
            throw new ClassroomAccountUnverifiedException;
        }

        for ($attempt = 0; ; $attempt++) {
            try {
                return DB::transaction(fn (): ClassroomEnrollment => $this->join($user, $token, $studentNumber, $attempt), self::TRANSACTION_ATTEMPTS);
            } catch (ClassroomStaffChangedException $exception) {
                if ($attempt + 1 >= self::MAX_ATTEMPTS) {
                    throw $exception;
                }
            } catch (UniqueConstraintViolationException $exception) {
                // A generated seat slug taken meanwhile: try the next one. A
                // second active enrollment is answered inside join().
                if ($attempt + 1 >= self::MAX_ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }

    private function join(User $user, string $token, ?string $studentNumber, int $attempt): ClassroomEnrollment
    {
        // Users first, then the class (the order of every class path): the
        // participant and the staff are held with FOR KEY SHARE, which only an
        // account deletion conflicts with. Deleting an account locks its user
        // row and then reaches classrooms through `created_by`, so taking the
        // class first here could deadlock with it.
        $invitation = ClassroomInvitations::find($token);
        $lockedUserIds = $this->lockUsers($user, $invitation?->classroom()->first() ?? ClassroomJoinLinks::find($token));

        if (! in_array($user->id, $lockedUserIds, true)) {
            throw new AuthenticationException;
        }

        if ($invitation === null) {
            $classroom = ClassroomJoinLinks::lock($token);
            // Invited from a CSV with the address this account signs in with,
            // and joining through the link instead: the invitation's place
            // and row are used, so one person never holds two places.
            $invitation = ClassroomInvitations::liveFor($classroom, $user);
        } else {
            $classroom = Classroom::query()->whereKey($invitation->classroom_id)->lockForUpdate()->first()
                ?? throw new ClassroomInviteInvalidException;
            $invitation = ClassroomInvitations::lock($token, $classroom);
        }

        $refusal = $this->joinRules->refusal($user, $classroom, holdsPlace: $invitation !== null);

        if ($refusal !== null) {
            throw $refusal;
        }

        // Removed by a teacher (slice A5): the class link does not bring them
        // back, so removing someone who came through a leaked link sticks.
        // A new invitation from a teacher, used directly or matched by the
        // address above, still does.
        if ($invitation === null && ClassroomEnrollment::query()
            ->where('classroom_id', $classroom->id)
            ->where('user_id', $user->id)
            ->where('status', ClassroomEnrollmentStatus::Removed)
            ->exists()) {
            throw ClassroomParticipantRemovedException::forJoin();
        }

        // A teacher or mentor added after the user rows were locked: start
        // over, so the new staff member is locked and becomes a viewer too.
        $staffIds = $this->staffAccess->validStaffUserIds($classroom);

        if (array_diff($staffIds, $lockedUserIds) !== []) {
            throw new ClassroomStaffChangedException;
        }

        $studentNumber = $this->studentNumberFor($classroom, $invitation->student_number ?? $studentNumber);

        $host = $classroom->host()->firstOrFail();
        $seatProfile = $this->rules->seatProfileFor($host);

        if ($seatProfile !== null) {
            LimitProfile::query()->whereKey($seatProfile->id)->sharedLock()->firstOrFail();
        }

        // A number, not the participant's name: the seat's name shows on
        // project pages, emails, and audit, and outlives nothing personal.
        $seatNumber = ClassroomEnrollment::query()->where('classroom_id', $classroom->id)->whereNotNull('joined_at')->count() + 1;
        $suffix = ClassroomRules::SEAT_NAME_SEPARATOR.ClassroomRules::SEAT_NAME_PREFIX.$seatNumber;

        $seat = Workspace::query()->create([
            'name' => mb_substr($classroom->name, 0, ClassroomRules::SEAT_NAME_MAX_LENGTH - mb_strlen($suffix)).$suffix,
            'slug' => $this->slugs->generate($classroom->name.$suffix, $attempt),
            'type' => WorkspaceType::ClassSeat,
            'limit_profile_id' => $seatProfile?->id,
            'limit_profile_source' => $seatProfile === null ? null : LimitProfileSource::Classroom,
        ]);

        WorkspaceMember::query()->create([
            'workspace_id' => $seat->id,
            'user_id' => $user->id,
            'role' => WorkspaceRole::Owner,
        ]);

        // Only staff who still qualify through the host; their user rows are
        // held. A teacher trying the class as a participant stays the owner.
        foreach ($staffIds as $staffUserId) {
            if ($staffUserId === $user->id) {
                continue;
            }

            WorkspaceMember::query()->create([
                'workspace_id' => $seat->id,
                'user_id' => $staffUserId,
                'role' => WorkspaceRole::Viewer,
            ]);
        }

        $joined = [
            'user_id' => $user->id,
            'seat_workspace_id' => $seat->id,
            'status' => ClassroomEnrollmentStatus::Active,
            'student_number' => $studentNumber,
            'joined_at' => now(),
        ];

        try {
            if ($invitation === null) {
                $enrollment = ClassroomEnrollment::query()->create([
                    'classroom_id' => $classroom->id,
                    'source' => ClassroomEnrollmentSource::Link,
                    ...$joined,
                ]);
            } else {
                // The row keeps the CSV name and address, so the teacher sees
                // which account accepted it; the token is single use.
                $invitation->update([...$joined, 'invite_token_hash' => null]);
                $enrollment = $invitation;
            }
        } catch (UniqueConstraintViolationException $exception) {
            // The partial unique index behind the class row lock: another
            // join of this account won. Answered here, where the class is
            // known; the transaction rolls back the seat made above.
            if (str_contains($exception->getMessage(), self::ENROLLMENT_UNIQUE_INDEX)) {
                throw new ClassroomAlreadyJoinedException($classroom->id, null);
            }

            throw $exception;
        }

        WorkspaceAudit::record($user, 'workspace.created', $seat, [
            'type' => WorkspaceType::ClassSeat->value,
            'classroom_id' => $classroom->id,
        ]);
        ClassroomAudit::record($user, 'classroom.joined', $classroom, [
            'enrollment_id' => $enrollment->id,
            'seat_workspace_id' => $seat->id,
            'source' => $enrollment->source->value,
        ]);

        return $enrollment->setRelation('classroom', $classroom)->setRelation('seatWorkspace', $seat);
    }

    /**
     * Holds the participant and the class's staff, in ID order, against an
     * account deletion until this transaction ends. Returns the IDs whose
     * rows still exist.
     *
     * @return list<int>
     */
    private function lockUsers(User $user, Classroom $classroom): array
    {
        $ids = ClassroomStaff::query()->where('classroom_id', $classroom->id)->pluck('user_id')->push($user->id)->unique()->all();

        /** @var list<int> */
        return User::query()
            ->whereKey($ids)
            ->orderBy('id')
            ->lock(self::KEY_SHARE)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * The student number to keep: required when the class asks for one,
     * dropped when it does not. An invitation's number from the CSV wins over
     * the one typed on joining, and a different typed number is ignored, not
     * refused: the teacher's roster is the record, joining through the class
     * link with an invited address cannot tell the client an invitation
     * exists (so it must ignore one there anyway), and refusing only on a
     * mismatch would let a token holder test numbers until one passes. The
     * response carries the number kept, and the public invitation says
     * `student_number_provided`, so the Console does not ask. Read under the
     * lock, so a teacher switching the setting meanwhile is honoured.
     */
    private function studentNumberFor(Classroom $classroom, ?string $studentNumber): ?string
    {
        if (! $classroom->asks_student_number) {
            return null;
        }

        $studentNumber = $studentNumber === null ? '' : Str::of($studentNumber)->trim()->toString();

        if ($studentNumber === '') {
            throw ValidationException::withMessages([
                'student_number' => ['Kelas ini meminta NIM. Isi NIM kamu untuk bergabung.'],
            ]);
        }

        return $studentNumber;
    }
}
