<?php

declare(strict_types=1);

use App\Enums\ClassroomEnrollmentSource;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\WorkspaceRole;
use App\Models\ClassroomEnrollment;
use App\Models\ClassroomStaff;
use App\Models\DatabaseExport;
use App\Models\Deployment;
use App\Models\EnvironmentVariable;
use App\Models\ManagedBucket;
use App\Models\ManagedDatabase;
use App\Models\ManagedValkey;
use App\Models\Project;
use App\Models\ProjectDomain;
use App\Models\ProjectProcess;
use App\Models\ProjectSchedule;
use App\Models\ScheduleRun;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route as Router;

uses(RefreshDatabase::class);

/** Routes under a workspace that a member without the second factor still reaches, or that are not theirs to begin with. */
const OPEN_ROUTES = [
    'api.v1.app.workspaces.show' => 200,
    // Reached, and refused for another reason: they are the class's last teacher.
    'api.v1.app.workspaces.leave' => 409,
    // Only for participants of the class, whom the requirement never concerns.
    'api.v1.app.classrooms.me.assignments.index' => 403,
    'api.v1.app.assignments.project.update' => 403,
    'api.v1.app.assignments.submission.show' => 403,
    'api.v1.app.assignments.submission.store' => 403,
    'api.v1.app.assignments.submission.checks' => 403,
    // Only out of a class seat, by its participant.
    'api.v1.app.projects.move-to-personal' => 403,
];

/** @return list<Route> every Console route that names something inside a workspace */
function workspaceRoutes(): array
{
    $parameters = ['workspace', 'project', 'classroom', 'assignment'];

    return array_values(array_filter(
        iterator_to_array(Router::getRoutes()->getIterator()),
        static fn (Route $route): bool => str_starts_with($route->uri(), 'api/v1/app/') && array_intersect($parameters, $route->parameterNames()) !== [],
    ));
}

test('every route into a requiring team refuses an owner without two-factor authentication, except the listed ones', function (): void {
    Http::preventStrayRequests();
    config([
        ...array_fill_keys(['sakala.workers.enabled', 'sakala.schedules.enabled', 'sakala.valkey.enabled', 'sakala.learn.enabled', 'sakala.uptime.enabled', 'sakala.runtime_log_search.enabled', 'sakala.custom_domains.enabled', 'sakala.usage_metering.enabled', 'sakala.abuse_reports.enabled', 'sakala.email_delivery_enabled'], true),
        'sakala.rate_limits.api' => 10_000,
    ]);
    // An owner and a teacher: whoever may do the most.
    $user = User::factory()->create();
    $team = learnHost($user);
    addWorkspaceMember($team, $compliant = User::factory()->create(), WorkspaceRole::Owner);
    enrolInTwoFactor($compliant);
    $project = Project::factory()->inWorkspace($team, $user)->create();
    $schedule = ProjectSchedule::factory()->for($project)->create();
    $classroom = learnClassroom($user, $team);
    $invited = static fn (): string => ClassroomEnrollment::query()->create([
        'classroom_id' => $classroom->id,
        'status' => ClassroomEnrollmentStatus::Invited,
        'source' => ClassroomEnrollmentSource::Csv,
        'invited_email' => fake()->unique()->safeEmail(),
    ])->id;
    $database = ManagedDatabase::factory()->inWorkspace($team)->create();
    $ids = [
        'workspace' => $team->id,
        'member' => WorkspaceMember::query()->where('workspace_id', $team->id)->where('user_id', $compliant->id)->value('id'),
        'project' => $project->id,
        'deployment' => Deployment::factory()->for($project)->create()->id,
        'environmentVariable' => EnvironmentVariable::factory()->for($project)->create()->id,
        'process' => ProjectProcess::factory()->for($project)->create()->id,
        'schedule' => $schedule->id,
        'run' => ScheduleRun::factory()->for($schedule, 'schedule')->create()->id,
        'domain' => ProjectDomain::factory()->for($project)->create()->id,
        'database' => $database->id,
        'export' => DatabaseExport::factory()->of($database)->create()->id,
        'bucket' => ManagedBucket::factory()->inWorkspace($team)->create()->id,
        'valkey' => ManagedValkey::factory()->inWorkspace($team)->create()->id,
        'classroom' => $classroom->id,
        'staff' => ClassroomStaff::query()->where('classroom_id', $classroom->id)->value('id'),
        'enrollment' => $invited(),
        'assignment' => learnAssignment($user, $classroom)->id,
    ];
    $teamInvitation = WorkspaceInvitation::query()->create([
        'workspace_id' => $team->id,
        'email' => 'rani@example.test',
        'role' => WorkspaceRole::Member,
        'token_hash' => WorkspaceInvitation::hashToken('contoh'),
        'expires_at' => now()->addDay(),
    ])->id;
    enableTwoFactor();
    enableDatabaseExports();
    requireTwoFactorOf($team);
    $this->actingAs($user, 'web');

    $routes = workspaceRoutes();
    expect(count($routes))->toBeGreaterThan(90);
    $wrong = [];
    $open = [];

    // Leaving last, or everything after it would be a stranger's 403.
    usort($routes, static fn (Route $a, Route $b): int => ($a->getName() === 'api.v1.app.workspaces.leave') <=> ($b->getName() === 'api.v1.app.workspaces.leave'));

    foreach ($routes as $route) {
        $uri = '/'.preg_replace_callback('/\{(\w+)\??\}/', static fn (array $match): string => (string) match (true) {
            $match[1] === 'invitation' => str_contains($route->uri(), 'classrooms/') ? $ids['enrollment'] : $teamInvitation,
            default => $ids[$match[1]] ?? throw new LogicException("No {$match[1]} for {$route->uri()}: add one."),
        }, $route->uri());
        $method = $route->methods()[0];
        $response = $this->json($method, $uri);
        $name = (string) $route->getName();

        if (array_key_exists($name, OPEN_ROUTES)) {
            $open[$name] = $response->status();
        } elseif ($response->status() !== 403 || $response->json('code') !== 'WORKSPACE_TWO_FACTOR_REQUIRED') {
            $wrong[] = "{$method} {$route->uri()} ({$name}): {$response->status()} ".mb_substr((string) $response->getContent(), 0, 160);
        }
    }

    expect($wrong)->toBe([])
        ->and($open)->toEqualCanonicalizing(OPEN_ROUTES);
});
