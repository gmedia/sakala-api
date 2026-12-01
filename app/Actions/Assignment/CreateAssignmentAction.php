<?php

declare(strict_types=1);

namespace App\Actions\Assignment;

use App\Data\Learn\AssignmentSettingsData;
use App\Exceptions\Classroom\AssignmentLimitReachedException;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\User;
use App\Services\Learn\AssignmentRules;
use App\Support\Learn\AssignmentAudit;
use App\Support\Learn\AssignmentCheckPath;
use Illuminate\Support\Facades\DB;

/**
 * Adds an assignment at the end of a class's list. The count and the next
 * position are read under the class row lock, so two teachers adding at
 * once neither pass the limit nor share a position.
 */
final class CreateAssignmentAction
{
    /**
     * @throws ClassroomArchivedException
     * @throws AssignmentLimitReachedException
     */
    public function handle(User $actor, Classroom $classroom, AssignmentSettingsData $settings): Assignment
    {
        return DB::transaction(function () use ($actor, $classroom, $settings): Assignment {
            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();

            if (! $locked->acceptsParticipants()) {
                throw new ClassroomArchivedException;
            }

            $count = Assignment::query()->where('classroom_id', $locked->id)->count();

            if ($count >= AssignmentRules::MAX_PER_CLASSROOM) {
                throw new AssignmentLimitReachedException(AssignmentRules::MAX_PER_CLASSROOM);
            }

            $position = (int) Assignment::query()->where('classroom_id', $locked->id)->max('position') + 1;

            $assignment = Assignment::query()->create([
                'check_path' => AssignmentCheckPath::DEFAULT,
                'allows_late' => true,
                ...$settings->attributes(),
                'classroom_id' => $locked->id,
                'position' => $position,
            ]);

            AssignmentAudit::record($actor, 'assignment.created', $assignment, [
                'allows_late' => $assignment->allows_late,
                'has_template' => $assignment->template_repository !== null,
            ]);

            return $assignment->refresh();
        });
    }
}
