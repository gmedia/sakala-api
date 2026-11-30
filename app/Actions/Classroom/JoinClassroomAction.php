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
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\ClassroomStaff;
use App\Models\LimitProfile;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Learn\ClassroomRules;
use App\Support\Learn\ClassroomAudit;
use App\Support\Workspace\WorkspaceAudit;
use App\Support\Workspace\WorkspaceSlugGenerator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Joins a class through its link (ADR-026): an active enrollment and the
 * participant's class seat, in one transaction.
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
 * and a settings change is seen whole. Lock order: classrooms, then the seat
 * profile (shared, as attaching a profile does). The partial unique index on
 * active enrollments is the last line.
 */
final class JoinClassroomAction
{
    private const MAX_ATTEMPTS = 5;

    private const ENROLLMENT_UNIQUE_INDEX = 'classroom_enrollments_active_user_unique';

    public function __construct(
        private readonly ClassroomRules $rules,
        private readonly ClassroomJoinRules $joinRules,
        private readonly WorkspaceSlugGenerator $slugs,
    ) {}

    /**
     * @throws ClassroomAccountUnverifiedException
     * @throws ClassroomInviteInvalidException
     * @throws ClassroomArchivedException
     * @throws ClassroomAlreadyJoinedException
     * @throws ClassroomFullException
     */
    public function handle(User $user, string $token, ?string $studentNumber): ClassroomEnrollment
    {
        // Before the token, so an unverified account learns nothing about it.
        if (! $user->hasVerifiedEmail()) {
            throw new ClassroomAccountUnverifiedException;
        }

        for ($attempt = 0; ; $attempt++) {
            try {
                return DB::transaction(fn (): ClassroomEnrollment => $this->join($user, $token, $studentNumber, $attempt));
            } catch (UniqueConstraintViolationException $exception) {
                if (str_contains($exception->getMessage(), self::ENROLLMENT_UNIQUE_INDEX)) {
                    throw new ClassroomAlreadyJoinedException(null);
                }

                // A generated seat slug taken meanwhile: try the next one.
                if ($attempt + 1 >= self::MAX_ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }

    private function join(User $user, string $token, ?string $studentNumber, int $attempt): ClassroomEnrollment
    {
        $classroom = ClassroomJoinLinks::lock($token);

        $refusal = $this->joinRules->refusal($user, $classroom);

        if ($refusal !== null) {
            throw $refusal;
        }

        $studentNumber = $this->studentNumberFor($classroom, $studentNumber);

        $host = $classroom->host()->firstOrFail();
        $seatProfile = $this->rules->seatProfileFor($host);

        if ($seatProfile !== null) {
            LimitProfile::query()->whereKey($seatProfile->id)->sharedLock()->firstOrFail();
        }

        $seat = Workspace::query()->create([
            'name' => mb_substr($classroom->name.ClassroomRules::SEAT_NAME_SEPARATOR.$user->name, 0, 100),
            'slug' => $this->slugs->generate($classroom->name.' '.$user->username, $attempt),
            'type' => WorkspaceType::ClassSeat,
            'limit_profile_id' => $seatProfile?->id,
            'limit_profile_source' => $seatProfile === null ? null : LimitProfileSource::Classroom,
        ]);

        WorkspaceMember::query()->create([
            'workspace_id' => $seat->id,
            'user_id' => $user->id,
            'role' => WorkspaceRole::Owner,
        ]);

        // A teacher trying the class as a participant stays the seat's owner.
        ClassroomStaff::query()
            ->where('classroom_id', $classroom->id)
            ->where('user_id', '!=', $user->id)
            ->orderBy('id')
            ->pluck('user_id')
            ->each(fn (int $staffUserId) => WorkspaceMember::query()->create([
                'workspace_id' => $seat->id,
                'user_id' => $staffUserId,
                'role' => WorkspaceRole::Viewer,
            ]));

        $enrollment = ClassroomEnrollment::query()->create([
            'classroom_id' => $classroom->id,
            'user_id' => $user->id,
            'seat_workspace_id' => $seat->id,
            'status' => ClassroomEnrollmentStatus::Active,
            'source' => ClassroomEnrollmentSource::Link,
            'student_number' => $studentNumber,
            'joined_at' => now(),
        ]);

        WorkspaceAudit::record($user, 'workspace.created', $seat, [
            'type' => WorkspaceType::ClassSeat->value,
            'classroom_id' => $classroom->id,
        ]);
        ClassroomAudit::record($user, 'classroom.joined', $classroom, [
            'enrollment_id' => $enrollment->id,
            'seat_workspace_id' => $seat->id,
            'source' => ClassroomEnrollmentSource::Link->value,
        ]);

        return $enrollment->setRelation('classroom', $classroom)->setRelation('seatWorkspace', $seat);
    }

    /**
     * The student number to keep: required when the class asks for one,
     * dropped when it does not. Read under the lock, so a teacher switching
     * the setting meanwhile is honoured.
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
