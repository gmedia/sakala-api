<?php

declare(strict_types=1);

use App\Actions\Classroom\CreateClassroomAction;
use App\Actions\Classroom\CreateClassroomJoinLinkAction;
use App\Actions\Classroom\ImportClassroomRosterAction;
use App\Data\Classroom\ClassroomSettingsData;
use App\Enums\ClassroomStaffRole;
use App\Models\Classroom;
use App\Models\ClassroomStaff;
use App\Models\LimitProfile;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Classroom\ClassroomInvitationNotification;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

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

/** A CSV roster upload with exactly these bytes. */
function rosterUpload(string $contents, string $name = 'peserta.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $contents);
}

/**
 * Imports $csv into $classroom as $teacher, the way the API does, and
 * returns the invitation token mailed to each address (Notification::fake()
 * must be active).
 *
 * @return array<string, string> address => token
 */
function learnInvite(User $teacher, Classroom $classroom, string $csv): array
{
    app(ImportClassroomRosterAction::class)->handle($teacher, $classroom, $csv);

    return learnInvitationTokens();
}

/**
 * The latest invitation token mailed to each address so far.
 *
 * @return array<string, string> address => token
 */
function learnInvitationTokens(): array
{
    $addresses = [];

    foreach (Notification::sentNotifications()[AnonymousNotifiable::class] ?? [] as $byKey) {
        foreach ($byKey[ClassroomInvitationNotification::class] ?? [] as $sent) {
            $addresses[$sent['notifiable']->routes['mail']] = $sent['notification']->token;
        }
    }

    return $addresses;
}
