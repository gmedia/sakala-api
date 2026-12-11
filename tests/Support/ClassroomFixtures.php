<?php

declare(strict_types=1);

use App\Actions\Assignment\CreateAssignmentAction;
use App\Actions\Classroom\CreateClassroomAction;
use App\Actions\Classroom\CreateClassroomJoinLinkAction;
use App\Actions\Classroom\ImportClassroomRosterAction;
use App\Actions\Classroom\JoinClassroomAction;
use App\Actions\Classroom\SweepClassroomsAction;
use App\Data\Classroom\ClassroomSettingsData;
use App\Data\Classroom\ClassroomSweepData;
use App\Data\Learn\AssignmentSettingsData;
use App\Enums\ClassroomStaffRole;
use App\Enums\DeploymentStatus;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Models\AgentNode;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\ClassroomStaff;
use App\Models\Deployment;
use App\Models\LimitProfile;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Classroom\ClassroomInvitationNotification;
use App\Support\Domains\ProjectDomainGenerator;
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

/**
 * $participant joins $classroom through $token the way the API does; returns
 * the class seat they own.
 */
function learnJoin(User $participant, string $token, ?string $studentNumber = null): Workspace
{
    $enrollment = app(JoinClassroomAction::class)->handle($participant, $token, $studentNumber);

    return Workspace::query()->findOrFail($enrollment->seat_workspace_id);
}

/** An assignment on $classroom made the way the API makes it. */
function learnAssignment(User $teacher, Classroom $classroom, array $settings = []): Assignment
{
    return app(CreateAssignmentAction::class)->handle($teacher, $classroom, new AssignmentSettingsData([
        'title' => 'Deploy halaman profil',
        'due_at' => CarbonImmutable::now()->addWeek(),
        ...$settings,
    ]));
}

/**
 * A deployment of $project with the given status and sequence. A succeeded
 * one becomes the project's active deployment and the project runs, as the
 * agent's completion leaves it; no check job is queued.
 */
function learnDeployment(Project $project, DeploymentStatus $status, int $sequence, array $attributes = []): Deployment
{
    $deployment = Deployment::factory()->create([
        'project_id' => $project->id,
        'sequence' => $sequence,
        'status' => $status,
        'commit_sha' => sha1((string) $sequence),
        ...$attributes,
    ]);

    if ($status === DeploymentStatus::Succeeded) {
        $project->update([
            'active_deployment_id' => $deployment->id,
            'status' => ProjectStatus::Active,
            'runtime_status' => RuntimeStatus::Running,
        ]);
    }

    return $deployment;
}

/**
 * A project in $seat that runs: its succeeded deployment sits on a node, as
 * the agent leaves it, so it can be put to sleep (slice A5).
 */
function learnRunningProject(Workspace $seat, User $owner, array $attributes = []): Project
{
    $project = Project::factory()->inWorkspace($seat, $owner)->create($attributes);
    learnDeployment($project, DeploymentStatus::Succeeded, 1, ['agent_node_id' => AgentNode::factory()->create()->id]);

    return $project->refresh();
}

/** Runs classrooms:sweep the way the scheduler does and returns what it did. */
function learnSweep(): ClassroomSweepData
{
    return app(SweepClassroomsAction::class)->handle();
}

/** Projects live at https://<slug>.sakala.app, as on hosted Sakala, whatever the local .env says. */
function learnHostedProjectDomain(): void
{
    config([
        'sakala.project.default_domain' => 'sakala.app',
        'sakala.project.url_scheme' => 'https',
        'sakala.project.url_port' => null,
    ]);
    app()->forgetInstance(ProjectDomainGenerator::class);
}
