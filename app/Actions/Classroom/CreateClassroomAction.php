<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Actions\Workspace\WorkspaceOwnership;
use App\Data\Classroom\ClassroomSettingsData;
use App\Enums\ClassroomStaffRole;
use App\Enums\ClassroomStatus;
use App\Exceptions\Classroom\ClassroomLimitReachedException;
use App\Models\Classroom;
use App\Models\ClassroomStaff;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Learn\ClassroomRules;
use App\Support\Learn\ClassroomAudit;
use Illuminate\Support\Facades\DB;

/**
 * Creates a class on a team whose limit profile allows one more, with the
 * caller as its first teacher. The count runs under the host row lock, the
 * lock deleting the team takes too, so two requests cannot both take the last
 * place and a team cannot vanish from under a new class.
 */
final class CreateClassroomAction
{
    public function __construct(
        private readonly ClassroomRules $rules,
    ) {}

    /**
     * @throws ClassroomLimitReachedException
     */
    public function handle(User $actor, Workspace $host, ClassroomSettingsData $settings): Classroom
    {
        return DB::transaction(function () use ($actor, $host, $settings): Classroom {
            $locked = WorkspaceOwnership::lock($host);

            $limit = $this->rules->maxClassroomsFor($locked);
            $current = $this->rules->heldClassroomsIn($locked);

            if ($current >= $limit) {
                throw new ClassroomLimitReachedException($limit, $current);
            }

            $classroom = Classroom::query()->create([
                'host_workspace_id' => $locked->id,
                'status' => ClassroomStatus::Active,
                'archive_days' => ClassroomRules::DEFAULT_ARCHIVE_DAYS,
                'asks_student_number' => false,
                'created_by' => $actor->id,
                ...$settings->attributes(),
            ]);

            ClassroomStaff::query()->create([
                'classroom_id' => $classroom->id,
                'user_id' => $actor->id,
                'role' => ClassroomStaffRole::Teacher,
            ]);

            ClassroomAudit::record($actor, 'classroom.created', $classroom, [
                'asks_student_number' => $classroom->asks_student_number,
                'archive_days' => $classroom->archive_days,
            ]);

            return $classroom->refresh();
        });
    }
}
