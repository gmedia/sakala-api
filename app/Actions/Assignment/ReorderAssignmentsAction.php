<?php

declare(strict_types=1);

namespace App\Actions\Assignment;

use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\User;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Puts a class's assignments in the order given: every assignment of the
 * class exactly once, read under the class row lock, so an assignment added
 * or deleted meanwhile makes the request fail instead of losing a position.
 */
final class ReorderAssignmentsAction
{
    /**
     * @param  list<string>  $assignmentIds
     *
     * @throws ClassroomArchivedException
     * @throws ValidationException
     */
    public function handle(User $actor, Classroom $classroom, array $assignmentIds): void
    {
        DB::transaction(function () use ($actor, $classroom, $assignmentIds): void {
            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            if (! $locked->acceptsParticipants()) {
                throw new ClassroomArchivedException;
            }

            $current = Assignment::query()->where('classroom_id', $locked->id)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
            $given = $assignmentIds;

            if (count($given) !== count(array_unique($given)) || array_diff($current, $given) !== [] || array_diff($given, $current) !== []) {
                throw ValidationException::withMessages([
                    'assignment_ids' => 'Sebutkan setiap penugasan kelas ini tepat satu kali.',
                ]);
            }

            foreach ($given as $index => $id) {
                Assignment::query()->whereKey($id)->update(['position' => $index + 1]);
            }

            ClassroomAudit::record($actor, 'assignment.reordered', $locked, ['assignment_ids' => $given]);
        });
    }
}
