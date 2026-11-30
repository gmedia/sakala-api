<?php

declare(strict_types=1);

use App\Actions\Classroom\CreateClassroomAction;
use App\Actions\Classroom\CreateClassroomJoinLinkAction;
use App\Data\Classroom\ClassroomSettingsData;
use App\Enums\ClassroomStaffRole;
use App\Models\Classroom;
use App\Models\ClassroomStaff;
use App\Models\LimitProfile;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * A team owned by $teacher under a host profile that allows classes
 * (ADR-026), with a class seat profile.
 *
 * @param  array<string, mixed>  $profile  Overrides of the host profile.
 */
function learnHost(User $teacher, array $profile = []): Workspace
{
    $seatProfile = LimitProfile::factory()->create(['name' => 'Ruang peserta '.fake()->unique()->numerify('####'), 'max_projects' => 2]);
    $hostProfile = LimitProfile::factory()->create([
        'max_classrooms' => 2,
        'max_classroom_participants' => 10,
        'classroom_seat_limit_profile_id' => $seatProfile->id,
        ...$profile,
    ]);

    return Workspace::factory()->ownedBy($teacher)->withProfile($hostProfile)->create();
}

/** A class on $host with $teacher as its teacher, made the way the API makes it. */
function learnClassroom(User $teacher, Workspace $host, array $settings = []): Classroom
{
    return app(CreateClassroomAction::class)->handle($teacher, $host, new ClassroomSettingsData(
        name: $settings['name'] ?? 'Pemrograman Web A',
        endsAt: $settings['ends_at'] ?? CarbonImmutable::now()->addMonths(3),
        archiveDays: $settings['archive_days'] ?? null,
        asksStudentNumber: $settings['asks_student_number'] ?? null,
    ));
}

/** A fresh class link token for $classroom. */
function learnJoinToken(User $teacher, Classroom $classroom): string
{
    return app(CreateClassroomJoinLinkAction::class)->handle($teacher, $classroom)->token;
}

function addClassroomStaff(Classroom $classroom, User $user, ClassroomStaffRole $role): ClassroomStaff
{
    return ClassroomStaff::query()->create(['classroom_id' => $classroom->id, 'user_id' => $user->id, 'role' => $role]);
}
