<?php

declare(strict_types=1);

use App\Actions\Project\MoveProjectToWorkspaceAction;
use App\Actions\Usage\GetWorkspaceUsageAction;
use App\Enums\UsageDayStatus;
use App\Enums\UsageStorageKind;
use App\Enums\UserRole;
use App\Enums\WorkspaceRole;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\ProjectUsageDay;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/** 26 December 2026, 10.00 WIB. */
const USAGE_READ_AT = '2026-12-26 03:00:00';

beforeEach(function (): void {
    config(['sakala.usage_metering.enabled' => true, 'sakala.learn.enabled' => true]);
    Notification::fake();
    Queue::fake();
    Http::fake();
    $this->travelTo(CarbonImmutable::parse(USAGE_READ_AT, 'UTC'));
    $this->owner = User::factory()->create();
    $this->workspace = teamWorkspace($this->owner);
});

function readWorkspaceUsage(object $test, User $user, Workspace $workspace, string $query = '?from=2026-12-21&to=2026-12-26'): TestResponse
{
    return $test->actingAs($user, 'web')->getJson("/api/v1/app/workspaces/{$workspace->id}/usage{$query}");
}

function readProjectUsage(object $test, User $user, Project $project, string $query = '?from=2026-12-21&to=2026-12-26'): TestResponse
{
    return $test->actingAs($user, 'web')->getJson("/api/v1/app/projects/{$project->id}/usage{$query}");
}

/** The states a day can be in: 22 closed, 23 missed, 24 open, 25 counted while it ran, 26 today, 21 before metering. */
function usageJournalOfEveryState(): void
{
    usageJournalDay('2026-12-22');
    usageJournalDay('2026-12-23', UsageDayStatus::Missed, 0);
    usageJournalDay('2026-12-24', UsageDayStatus::Metered);
    usageJournalDay('2026-12-25', UsageDayStatus::Metered, computedAt: '2026-12-25 05:00:00');
}

test('every state of a day is told apart, and only counted days have figures', function (): void {
    usageJournalOfEveryState();
    $project = Project::factory()->inWorkspace($this->workspace, $this->owner)->create();
    projectUsageRow($this->workspace, $project->id, '2026-12-22', ['web_container_minutes' => 100]);
    workspaceUsageRow($this->workspace, '2026-12-22', ['web_container_minutes' => 100, 'coverage_ratio' => 1]);
    projectUsageRow($this->workspace, $project->id, '2026-12-25', ['web_container_minutes' => 7]);
    workspaceUsageRow($this->workspace, '2026-12-25', ['web_container_minutes' => 7]);

    $data = readWorkspaceUsage($this, $this->owner, $this->workspace)->assertOk()->json('data');
    $days = collect($data['days'])->keyBy('day');

    expect($days->map(fn (array $day): string => $day['state'])->all())->toBe([
        '2026-12-21' => 'unavailable',
        '2026-12-22' => 'closed',
        '2026-12-23' => 'missed',
        '2026-12-24' => 'metered',
        '2026-12-25' => 'pending',
        '2026-12-26' => 'pending',
    ]);

    foreach (['2026-12-21', '2026-12-23', '2026-12-25', '2026-12-26'] as $day) {
        expect($days[$day])->toMatchArray(['computed_at' => null, 'compute' => null, 'storage' => null]);
    }

    // Counted, and nothing was used: a real zero, where no coverage applies.
    expect($days['2026-12-24']['compute'])->toBe([
        'web_container_minutes' => 0, 'worker_container_minutes' => 0, 'job_seconds' => 0, 'build_seconds' => 0,
        'memory_mb_minutes' => 0, 'cpu_core_minutes' => 0, 'coverage_ratio' => null, 'is_complete' => null,
    ])->and($data['period'])->toBe([
        'from' => '2026-12-21', 'to' => '2026-12-26', 'timezone' => 'Asia/Jakarta', 'is_final' => false,
        'closed_days' => 1, 'metered_days' => 1, 'pending_days' => 2, 'missed_days' => 1, 'unavailable_days' => 1,
    ])->and($data['totals']['compute']['web_container_minutes'])->toBe(100)
        ->and($data['projects'])->toHaveCount(1)
        ->and($data['projects'][0]['web_container_minutes'])->toBe(100);
});

test('a period of final days is final, and one without a counted day has no totals', function (): void {
    usageJournalOfEveryState();

    readWorkspaceUsage($this, $this->owner, $this->workspace, '?from=2026-12-21&to=2026-12-23')->assertOk()
        ->assertJsonPath('data.period.is_final', true)
        ->assertJsonPath('data.totals.compute.web_container_minutes', 0);
    readWorkspaceUsage($this, $this->owner, $this->workspace, '?from=2026-12-25&to=2026-12-26')->assertOk()
        ->assertJsonPath('data.totals', ['compute' => null, 'storage' => null])
        ->assertJsonPath('data.projects', [])
        ->assertJsonPath('data.projects_count', 0);
});

test('an incomplete day is marked, in the day and in the totals', function (): void {
    usageJournalDay('2026-12-22');
    usageJournalDay('2026-12-23');
    $project = Project::factory()->inWorkspace($this->workspace, $this->owner)->create();

    foreach (['2026-12-22' => 0.95, '2026-12-23' => 0.9499] as $day => $coverage) {
        projectUsageRow($this->workspace, $project->id, $day, ['web_container_minutes' => 60, 'cpu_core_minutes' => 1.5, 'coverage_ratio' => $coverage]);
        workspaceUsageRow($this->workspace, $day, ['web_container_minutes' => 60, 'cpu_core_minutes' => 1.5, 'coverage_ratio' => $coverage, 'storage_coverage_ratio' => $coverage]);
    }

    readWorkspaceUsage($this, $this->owner, $this->workspace, '?from=2026-12-22&to=2026-12-23')->assertOk()
        ->assertJsonPath('data.days.0.compute.is_complete', true)
        ->assertJsonPath('data.days.1.compute.is_complete', false)
        ->assertJsonPath('data.days.1.storage.is_complete', false)
        ->assertJsonPath('data.totals.compute.web_container_minutes', 120)
        ->assertJsonPath('data.totals.compute.coverage_ratio', 0.9499)
        ->assertJsonPath('data.totals.compute.is_complete', false)
        ->assertJsonPath('data.totals.compute.incomplete_days', 1)
        ->assertJsonPath('data.totals.storage.incomplete_days', 1)
        ->assertJsonPath('data.projects.0.incomplete_days', 1)
        ->assertJsonPath('data.projects.0.coverage_ratio', 0.9499)
        ->assertJsonPath('data.projects.0.cpu_core_minutes', 3);
});

test('storage tells nothing, empty, and unknown apart per kind', function (): void {
    usageJournalDay('2026-12-22');
    usageJournalDay('2026-12-23', storageHours: 6);
    workspaceUsageRow($this->workspace, '2026-12-22', [
        'database_bytes_max' => 500, 'database_byte_hours' => 900, 'valkey_reserved_byte_hours' => 640, 'storage_coverage_ratio' => 0.9583,
    ]);
    // 00.00 and 23.00 WIB, both ends of the day.
    usageStorageSample($this->workspace, UsageStorageKind::Database, '2026-12-22', 0, 400);
    usageStorageSample($this->workspace, UsageStorageKind::Database, '2026-12-22', 23, 500);
    usageStorageSample($this->workspace, UsageStorageKind::ValkeyReserved, '2026-12-22', 3, 640);
    usageStorageSample($this->workspace, UsageStorageKind::ValkeyUsed, '2026-12-22', 3, null);
    // Of today, which no day of the answer may count.
    usageStorageSample($this->workspace, UsageStorageKind::Bucket, '2026-12-24', 0, 9);

    $response = readWorkspaceUsage($this, $this->owner, $this->workspace, '?from=2026-12-22&to=2026-12-23')->assertOk();

    $response->assertJsonPath('data.days.0.storage', [
        'database' => ['bytes_max' => 500, 'byte_hours' => 900],
        'bucket' => null,
        'valkey' => ['used_bytes_max' => null, 'reserved_byte_hours' => 640],
        'coverage_ratio' => 0.9583,
        'is_complete' => true,
        // No row that day: nothing was stored, as far as six hourly snapshots can tell.
    ])->assertJsonPath('data.days.1.storage', [
        'database' => null, 'bucket' => null, 'valkey' => null, 'coverage_ratio' => 0.25, 'is_complete' => false,
    ])->assertJsonPath('data.totals.storage', [
        'database' => ['bytes_max' => 500, 'byte_hours' => 900],
        'bucket' => null,
        'valkey' => ['used_bytes_max' => null, 'reserved_byte_hours' => 640],
        'coverage_ratio' => 0.25,
        'is_complete' => false,
        'incomplete_days' => 1,
    ]);
});

test('an empty bucket is zero, not missing', function (): void {
    usageJournalDay('2026-12-22');
    workspaceUsageRow($this->workspace, '2026-12-22');
    usageStorageSample($this->workspace, UsageStorageKind::Bucket, '2026-12-22', 5, 0);

    readWorkspaceUsage($this, $this->owner, $this->workspace, '?from=2026-12-22&to=2026-12-22')->assertOk()
        ->assertJsonPath('data.days.0.storage.bucket', ['bytes_max' => 0, 'byte_hours' => 0]);
});

test('a purged or moved project has no name, a deleted one keeps it until its purge', function (): void {
    usageJournalDay('2026-12-22');
    $present = Project::factory()->inWorkspace($this->workspace, $this->owner)->create(['name' => 'Toko']);
    $deleted = Project::factory()->inWorkspace($this->workspace, $this->owner)->create(['name' => 'Blog lama']);
    $deleted->delete();
    $elsewhere = teamWorkspace(User::factory()->create());
    $moved = Project::factory()->inWorkspace($elsewhere, $this->owner)->create(['name' => 'nama-rahasia-tim-lain', 'slug' => 'slug-rahasia-tim-lain']);
    $purged = (string) Str::uuid7();

    foreach ([$present->id => 40, $deleted->id => 30, $moved->id => 20, $purged => 10] as $id => $minutes) {
        projectUsageRow($this->workspace, (string) $id, '2026-12-22', ['web_container_minutes' => $minutes]);
    }

    $response = readWorkspaceUsage($this, $this->owner, $this->workspace)->assertOk();

    expect(collect($response->json('data.projects'))->map(fn (array $row): array => [$row['project_id'], $row['state'], $row['name']])->all())->toBe([
        [$present->id, 'present', 'Toko'],
        [$deleted->id, 'deleted', 'Blog lama'],
        [$moved->id, 'gone', null],
        [$purged, 'gone', null],
    ])->and($response->getContent())->not->toContain('rahasia-tim-lain');
});

test('the project list is cut, and says of how many', function (): void {
    usageJournalDay('2026-12-22');

    for ($index = 0; $index <= GetWorkspaceUsageAction::MAX_PROJECTS; $index++) {
        projectUsageRow($this->workspace, (string) Str::uuid7(), '2026-12-22', ['web_container_minutes' => $index]);
    }

    readWorkspaceUsage($this, $this->owner, $this->workspace)->assertOk()
        ->assertJsonCount(GetWorkspaceUsageAction::MAX_PROJECTS, 'data.projects')
        ->assertJsonPath('data.projects_count', GetWorkspaceUsageAction::MAX_PROJECTS + 1)
        ->assertJsonPath('data.projects.0.web_container_minutes', GetWorkspaceUsageAction::MAX_PROJECTS);
});

test('every member reads the usage of the workspace, and nobody else does', function (): void {
    [$member, $viewer, $outsider] = User::factory()->count(3)->create()->all();
    addWorkspaceMember($this->workspace, $member, WorkspaceRole::Member);
    addWorkspaceMember($this->workspace, $viewer, WorkspaceRole::Viewer);
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    foreach ([$this->owner, $member, $viewer] as $user) {
        readWorkspaceUsage($this, $user, $this->workspace)->assertOk();
    }

    readWorkspaceUsage($this, $outsider, $this->workspace)->assertForbidden();
    // Admins have a route of their own, as for everything about a workspace.
    readWorkspaceUsage($this, $admin, $this->workspace)->assertForbidden();
    $this->actingAs($admin, 'web')->getJson("/api/v1/admin/workspaces/{$this->workspace->id}/usage")->assertOk()
        ->assertJsonPath('data.workspace_id', $this->workspace->id);
    $this->actingAs($this->owner, 'web')->getJson("/api/v1/admin/workspaces/{$this->workspace->id}/usage")->assertForbidden();
});

test('reading usage needs a session', function (): void {
    $project = Project::factory()->inWorkspace($this->workspace, $this->owner)->create();

    $this->getJson("/api/v1/app/workspaces/{$this->workspace->id}/usage")->assertUnauthorized();
    $this->getJson("/api/v1/app/projects/{$project->id}/usage")->assertUnauthorized();
    $this->getJson("/api/v1/app/workspaces/{$this->workspace->id}/quotas")->assertUnauthorized();
});

test('no figure of another workspace is in the answer', function (): void {
    usageJournalDay('2026-12-22');
    $other = teamWorkspace(User::factory()->create());
    projectUsageRow($other, (string) Str::uuid7(), '2026-12-22', ['web_container_minutes' => 99]);
    workspaceUsageRow($other, '2026-12-22', ['web_container_minutes' => 99, 'database_bytes_max' => 99]);
    usageStorageSample($other, UsageStorageKind::Database, '2026-12-22', 1, 99);

    readWorkspaceUsage($this, $this->owner, $this->workspace, '?from=2026-12-22&to=2026-12-22')->assertOk()
        ->assertJsonPath('data.totals.compute.web_container_minutes', 0)
        ->assertJsonPath('data.totals.storage.database', null)
        ->assertJsonPath('data.projects', []);
});

test('the participant and the class staff read a class seat, the host team and classmates do not', function (): void {
    $hostOwner = User::factory()->create();
    $teacher = User::factory()->create();
    $colleague = User::factory()->create();
    [$participant, $classmate] = User::factory()->count(2)->create()->all();
    $host = learnHost($hostOwner);
    addWorkspaceMember($host, $teacher, WorkspaceRole::Member);
    addWorkspaceMember($host, $colleague, WorkspaceRole::Member);
    $token = learnJoinToken($teacher, learnClassroom($teacher, $host));
    $seat = learnJoin($participant, $token);
    learnJoin($classmate, $token);

    foreach (['usage', 'quotas'] as $endpoint) {
        $url = "/api/v1/app/workspaces/{$seat->id}/{$endpoint}";
        $this->actingAs($participant, 'web')->getJson($url)->assertOk();
        $this->actingAs($teacher, 'web')->getJson($url)->assertOk();
        $this->actingAs($colleague, 'web')->getJson($url)->assertForbidden();
        $this->actingAs($classmate, 'web')->getJson($url)->assertForbidden();
    }
});

test('a project shows its own days, and only names those counted for its former workspace', function (): void {
    usageJournalOfEveryState();
    $former = teamWorkspace(User::factory()->create());
    $project = Project::factory()->inWorkspace($this->workspace, $this->owner)->create();
    projectUsageRow($former, $project->id, '2026-12-22', ['web_container_minutes' => 987654]);
    projectUsageRow($this->workspace, $project->id, '2026-12-24', ['web_container_minutes' => 30, 'coverage_ratio' => 1]);

    $response = readProjectUsage($this, $this->owner, $project)->assertOk()
        ->assertJsonPath('data.project_id', $project->id)
        ->assertJsonPath('data.period.moved_days', 1)
        ->assertJsonPath('data.period.closed_days', 0)
        ->assertJsonPath('data.totals.web_container_minutes', 30);

    expect(collect($response->json('data.days'))->map(fn (array $day): array => [$day['state'], $day['compute']['web_container_minutes'] ?? null])->all())->toBe([
        ['unavailable', null], ['moved', null], ['missed', null], ['metered', 30], ['pending', null], ['pending', null],
    ])->and($response->getContent())->not->toContain($former->id)->not->toContain('987654');
});

test('days of a former workspace stay marked after that workspace is deleted, not zero', function (): void {
    foreach (['2026-12-21', '2026-12-22', '2026-12-23'] as $day) {
        usageJournalDay($day);
    }

    $seat = teamWorkspace($this->owner);
    $personal = $this->owner->personalWorkspace()->firstOrFail();
    $project = Project::factory()->inWorkspace($seat, $this->owner)->create();
    projectUsageRow($seat, $project->id, '2026-12-21', ['web_container_minutes' => 1440, 'coverage_ratio' => 1]);
    // Moved on the 22nd at 12.00 WIB: that day is the new owner's.
    AuditEvent::factory()->create([
        'action' => MoveProjectToWorkspaceAction::AUDIT_ACTION, 'subject_type' => Project::class, 'subject_id' => $project->id,
        'metadata' => ['from_workspace_id' => $seat->id], 'created_at' => CarbonImmutable::parse('2026-12-22 05:00:00', 'UTC'),
    ]);
    $project->update(['workspace_id' => $personal->id]);
    projectUsageRow($personal, $project->id, '2026-12-22', ['web_container_minutes' => 10, 'coverage_ratio' => 1]);
    $seat->delete();

    $days = readProjectUsage($this, $this->owner, $project, '?from=2026-12-21&to=2026-12-23')->assertOk()
        ->assertJsonPath('data.totals.web_container_minutes', 10)
        ->json('data.days');

    expect(array_map(fn (array $day): array => [$day['state'], $day['compute']['web_container_minutes'] ?? null], $days))
        ->toBe([['moved', null], ['closed', 10], ['closed', 0]]);
});

test('without a start the period begins at the oldest day kept', function (): void {
    config(['sakala.usage_metering.retention_months' => 1]);
    $this->travelTo(CarbonImmutable::parse('2027-03-15 05:00:00', 'UTC'));

    readWorkspaceUsage($this, $this->owner, $this->workspace, '')->assertOk()->assertJsonPath('data.period.from', '2027-02-15');
    readWorkspaceUsage($this, $this->owner, $this->workspace, '?to=2027-02-14')->assertUnprocessable()->assertJsonValidationErrors(['to']);
});

test('whoever may view the project reads its usage', function (): void {
    $project = Project::factory()->inWorkspace($this->workspace, $this->owner)->create();
    $viewer = User::factory()->create();
    addWorkspaceMember($this->workspace, $viewer, WorkspaceRole::Viewer);

    readProjectUsage($this, $viewer, $project)->assertOk();
    readProjectUsage($this, User::factory()->create(['role' => UserRole::Admin]), $project)->assertOk();
    readProjectUsage($this, User::factory()->create(), $project)->assertForbidden();
});

test('usage answers 404 while metering is off, and the limits page says so', function (): void {
    $project = Project::factory()->inWorkspace($this->workspace, $this->owner)->create();
    config(['sakala.usage_metering.enabled' => false]);
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    readWorkspaceUsage($this, $this->owner, $this->workspace)->assertNotFound();
    readProjectUsage($this, $this->owner, $project)->assertNotFound();
    $this->getJson('/api/v1/app/pilot-limits')->assertOk()
        ->assertJsonPath('data.usage_metering', ['enabled' => false, 'retention_months' => 13, 'max_period_days' => 92]);
    $this->getJson("/api/v1/app/workspaces/{$this->workspace->id}/quotas")->assertOk();
    $this->actingAs($admin, 'web')->getJson("/api/v1/admin/workspaces/{$this->workspace->id}/usage")->assertNotFound();
});

test('without dates the last 30 WIB days are read', function (): void {
    // 26 December, 00.30 WIB, is still the 25th in UTC.
    $this->travelTo(CarbonImmutable::parse('2026-12-25 17:30:00', 'UTC'));

    readWorkspaceUsage($this, $this->owner, $this->workspace, '')->assertOk()
        ->assertJsonPath('data.period.from', '2026-11-27')
        ->assertJsonPath('data.period.to', '2026-12-26')
        ->assertJsonCount(30, 'data.days');
});

test('a period is refused when it is malformed, reversed, in the future, too long, or past the retention', function (string $query, string $field): void {
    readWorkspaceUsage($this, $this->owner, $this->workspace, $query)->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'not a date' => ['?from=2026-02-30', 'from'],
    'an array' => ['?to[]=2026-12-01', 'to'],
    'reversed' => ['?from=2026-12-20&to=2026-12-19', 'from'],
    'tomorrow' => ['?to=2026-12-27', 'to'],
    '93 days' => ['?from=2026-09-25&to=2026-12-26', 'to'],
    'past the retention' => ['?from=2025-11-25&to=2025-12-01', 'from'],
    'year zero' => ['?from=0000-01-01&to=0000-01-02', 'to'],
]);

test('92 days are allowed', function (): void {
    readWorkspaceUsage($this, $this->owner, $this->workspace, '?from=2026-09-26&to=2026-12-26')->assertOk()->assertJsonCount(92, 'data.days');
});

test('the queries of an answer do not grow with days or projects', function (): void {
    $count = function (string $query): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        readWorkspaceUsage($this, $this->owner, $this->workspace, $query)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    usageJournalDay('2026-12-22');
    projectUsageRow($this->workspace, (string) Str::uuid7(), '2026-12-22');
    $small = $count('?from=2026-12-22&to=2026-12-22');

    foreach (range(1, 21) as $day) {
        usageJournalDay(sprintf('2026-12-%02d', $day));
        projectUsageRow($this->workspace, (string) Str::uuid7(), sprintf('2026-12-%02d', $day));
    }

    expect($count('?from=2026-10-01&to=2026-12-26'))->toBe($small);
});

test('PostgreSQL reads a workspace\'s days from its own index', function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Reads a PostgreSQL query plan.');
    }

    // A year of 200 other workspaces with one project each.
    $others = Workspace::factory()->count(200)->create()->modelKeys();
    DB::insert(
        "INSERT INTO project_usage_days (project_id, workspace_id, day, web_container_minutes, worker_container_minutes, job_seconds, build_seconds, memory_mb_minutes, cpu_core_minutes, computed_at)
         SELECT gen_random_uuid(), w::uuid, date '2026-12-25' - n, 1, 0, 0, 0, 0, 0, now() FROM unnest(string_to_array(?, ',')) w, generate_series(0, 364) n",
        [implode(',', $others)],
    );
    DB::statement('ANALYZE project_usage_days');
    $query = ProjectUsageDay::query()->where('workspace_id', $others[0])->whereIn('day', ['2026-12-22', '2026-12-23'])->toBase();
    $plan = collect(DB::select('EXPLAIN '.$query->toSql(), $query->getBindings()))->pluck('QUERY PLAN')->implode("\n");

    expect($plan)->toContain('project_usage_days_workspace_id_day_index')->not->toContain('Seq Scan');
});
