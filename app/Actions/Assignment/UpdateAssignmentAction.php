<?php

declare(strict_types=1);

namespace App\Actions\Assignment;

use App\Data\Learn\AssignmentSettingsData;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\User;
use App\Support\Learn\AssignmentAudit;
use Illuminate\Support\Facades\DB;

/**
 * Changes an assignment under the class row lock (the lock creating and
 * reordering take). The audit keeps the names of the fields that changed.
 * Submissions already made keep their `late` flag: it was decided when the
 * participant pressed "Kumpulkan".
 */
final class UpdateAssignmentAction
{
    /** @throws ClassroomArchivedException */
    public function handle(User $actor, Assignment $assignment, AssignmentSettingsData $settings): Assignment
    {
        return DB::transaction(function () use ($actor, $assignment, $settings): Assignment {
            /** @var Classroom $classroom */
            $classroom = Classroom::query()->whereKey($assignment->classroom_id)->lockForUpdate()->firstOrFail();

            if (! $classroom->acceptsParticipants()) {
                throw new ClassroomArchivedException;
            }

            /** @var Assignment $locked */
            $locked = Assignment::query()->whereKey($assignment->id)->firstOrFail();
            $locked->fill($settings->attributes());
            $changed = array_keys($locked->getDirty());

            if ($changed !== []) {
                $locked->save();
                AssignmentAudit::record($actor, 'assignment.updated', $locked, ['fields' => $changed]);
            }

            return $locked;
        });
    }
}
