<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Actions\Workspace\WorkspaceOwnership;
use App\Enums\ClassroomEnrollmentStatus;
use App\Exceptions\Classroom\ClassroomNotEmptyException;
use App\Models\Classroom;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a class nobody takes part in (ADR-026), with its staff and its
 * ended enrollments, so its team can be deleted afterwards. A class with
 * active participants is refused: their seats go with the end-of-class
 * cycle, never from under them. Lock order: the host, then the class, the
 * order joining and leaving the team keep.
 */
final class DeleteClassroomAction
{
    /**
     * @throws ClassroomNotEmptyException
     */
    public function handle(User $actor, Classroom $classroom): void
    {
        DB::transaction(function () use ($actor, $classroom): void {
            WorkspaceOwnership::lock($classroom->host()->firstOrFail());

            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            $participants = ClassroomEnrollment::query()
                ->where('classroom_id', $locked->id)
                ->whereIn('status', ClassroomEnrollmentStatus::heldValues())
                ->count();

            if ($participants > 0) {
                throw new ClassroomNotEmptyException($participants);
            }

            ClassroomAudit::record($actor, 'classroom.deleted', $locked);

            $locked->delete();
        });
    }
}
