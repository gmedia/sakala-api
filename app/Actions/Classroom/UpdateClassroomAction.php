<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Data\Classroom\ClassroomSettingsData;
use App\Models\Classroom;
use App\Models\User;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Support\Facades\DB;

/**
 * Changes a class's name, end date, archive days, or whether it asks for a
 * student number, under the class row lock that joining takes, so a join
 * sees the settings before or after the change, never half of it. The audit
 * keeps the names of the fields that changed, not their values.
 */
final class UpdateClassroomAction
{
    public function handle(User $actor, Classroom $classroom, ClassroomSettingsData $settings): Classroom
    {
        return DB::transaction(function () use ($actor, $classroom, $settings): Classroom {
            /** @var Classroom $locked */
            $locked = Classroom::query()->whereKey($classroom->id)->lockForUpdate()->firstOrFail();
            $locked->fill($settings->attributes());
            $changed = array_keys($locked->getDirty());

            if ($changed !== []) {
                $locked->save();
                ClassroomAudit::record($actor, 'classroom.updated', $locked, ['fields' => $changed]);
            }

            return $locked;
        });
    }
}
