<?php

declare(strict_types=1);

use App\Enums\LogStream;
use App\Enums\UserRole;
use App\Enums\WorkspaceRole;
use App\Exceptions\Deployment\LogSearchTooBroadException;
use App\Models\Deployment;
use App\Models\DeploymentLog;
use App\Models\Project;
use App\Models\ProjectRuntimeLogDay;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.runtime_log_search.enabled' => true]);
});

/** @return array{owner: User, project: Project, deployment: Deployment} */
function runtimeSearchProject(): array
{
    $owner = User::factory()->create();
    $project = Project::factory()->create(['user_id' => $owner->id]);
    $deployment = Deployment::factory()->for($project)->create(['sequence' => 3]);

    return compact('owner', 'project', 'deployment');
}

/** A stored runtime line, `$minutesAgo` before now. */
function runtimeSearchLine(Deployment $deployment, string $message, int $minutesAgo = 1, array $attributes = []): DeploymentLog
{
    static $sequence = 0;

    return DeploymentLog::factory()->create([
        'deployment_id' => $deployment->id,
        'project_id' => $deployment->project_id,
        'runtime' => true,
        'sequence' => ++$sequence,
        'stream' => LogStream::Stdout,
        'message' => '[runtime] '.$message,
        'recorded_at' => now()->subMinutes($minutesAgo),
        ...$attributes,
    ]);
}

function runtimeSearchUrl(Project $project, array $query = []): string
{
    return "/api/v1/app/projects/{$project->id}/runtime-logs".($query === [] ? '' : '?'.http_build_query($query));
}

// ─── Flag and access ─────────────────────────────────────────────────────────

test('the endpoint answers 404 while search is off', function (): void {
    config(['sakala.runtime_log_search.enabled' => false]);
    ['owner' => $owner, 'project' => $project] = runtimeSearchProject();

    $this->actingAs($owner)->getJson(runtimeSearchUrl($project))->assertNotFound();
});

test('owners, members, viewers, and admins may search; others may not', function (WorkspaceRole|string $who, int $status): void {
    $owner = User::factory()->create();
    $team = teamWorkspace($owner);
    $project = Project::factory()->create(['user_id' => $owner->id, 'workspace_id' => $team->id]);
    $reader = match ($who) {
        'admin' => User::factory()->create(['role' => UserRole::Admin]),
        'stranger' => User::factory()->create(),
        default => tap(User::factory()->create(), fn (User $user) => addWorkspaceMember($team, $user, $who)),
    };

    $this->actingAs($reader)->getJson(runtimeSearchUrl($project))->assertStatus($status);
})->with([
    'member' => [WorkspaceRole::Member, 200],
    'viewer' => [WorkspaceRole::Viewer, 200],
    'admin' => ['admin', 200],
    'stranger' => ['stranger', 403],
]);

test('a guest gets 401', function (): void {
    ['project' => $project] = runtimeSearchProject();

    $this->getJson(runtimeSearchUrl($project))->assertUnauthorized();
});

// ─── Response ────────────────────────────────────────────────────────────────

test('by default it lists the last 24 hours of runtime lines, newest first, without probe lines', function (): void {
    ['owner' => $owner, 'project' => $project, 'deployment' => $deployment] = runtimeSearchProject();
    $older = runtimeSearchLine($deployment, 'server started', minutesAgo: 30);
    $newer = runtimeSearchLine($deployment, 'GET /health 200', minutesAgo: 5, attributes: ['process' => 'queue', 'stream' => LogStream::Stderr]);
    runtimeSearchLine($deployment, '172.18.0.2 "GET / HTTP/1.1" 200 "sakala-uptime"', minutesAgo: 4);
    runtimeSearchLine($deployment, 'yesterday', minutesAgo: 25 * 60);
    // Not runtime, and another project's runtime line.
    DeploymentLog::factory()->create(['deployment_id' => $deployment->id, 'project_id' => $project->id, 'sequence' => 900, 'message' => '[docker-build] done']);
    $other = Deployment::factory()->create(['sequence' => 1]);
    runtimeSearchLine($other, 'server started');

    $response = $this->actingAs($owner)->getJson(runtimeSearchUrl($project))->assertOk();

    expect($response->json('data'))->toBe([
        [
            'id' => $newer->id,
            'deployment_id' => $deployment->id,
            'deployment_sequence' => 3,
            'sequence' => $newer->sequence,
            'stream' => 'stderr',
            'process' => 'queue',
            'message' => '[runtime] GET /health 200',
            'recorded_at' => $newer->recorded_at->toISOString(),
        ],
        [
            'id' => $older->id,
            'deployment_id' => $deployment->id,
            'deployment_sequence' => 3,
            'sequence' => $older->sequence,
            'stream' => 'stdout',
            'process' => null,
            'message' => '[runtime] server started',
            'recorded_at' => $older->recorded_at->toISOString(),
        ],
    ])->and($response->json('meta'))->toBe([
        'per_page' => 100,
        'next_cursor' => null,
        'window' => [
            'since' => now()->subDay()->toISOString(),
            'until' => now()->toISOString(),
        ],
        'retention_days' => 7,
        'today' => [
            'day' => now()->utc()->format('Y-m-d'),
            'limit_bytes' => 4194304,
            'used_bytes' => 0,
            'dropped_lines' => 0,
        ],
    ]);
});

test('include_probes brings the uptime probe lines back', function (): void {
    ['owner' => $owner, 'project' => $project, 'deployment' => $deployment] = runtimeSearchProject();
    runtimeSearchLine($deployment, '"GET / HTTP/1.1" 200 "Sakala-Uptime"');

    $this->actingAs($owner)->getJson(runtimeSearchUrl($project))->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($owner)->getJson(runtimeSearchUrl($project, ['include_probes' => 1]))->assertOk()->assertJsonCount(1, 'data');
});

test('meta.today shows the project budget used today', function (): void {
    ['owner' => $owner, 'project' => $project] = runtimeSearchProject();
    ProjectRuntimeLogDay::query()->create([
        'project_id' => $project->id, 'day' => now()->utc()->format('Y-m-d'), 'bytes' => 1234, 'lines' => 10, 'dropped_lines' => 7,
    ]);
    ProjectRuntimeLogDay::query()->create([
        'project_id' => $project->id, 'day' => now()->utc()->subDay()->format('Y-m-d'), 'bytes' => 99, 'lines' => 1,
    ]);

    $this->actingAs($owner)->getJson(runtimeSearchUrl($project))
        ->assertOk()
        ->assertJsonPath('meta.today.used_bytes', 1234)
        ->assertJsonPath('meta.today.dropped_lines', 7);
});

// ─── Filters ─────────────────────────────────────────────────────────────────

test('q is a case-insensitive substring with %, _ and \\ taken literally', function (): void {
    ['owner' => $owner, 'project' => $project, 'deployment' => $deployment] = runtimeSearchProject();
    runtimeSearchLine($deployment, 'Database ERROR: timeout');
    runtimeSearchLine($deployment, 'cpu at 100% now');
    runtimeSearchLine($deployment, 'cpu at 1000 now');
    runtimeSearchLine($deployment, 'user_id=7');
    runtimeSearchLine($deployment, 'userXid=7');
    runtimeSearchLine($deployment, 'path C:\\temp');

    $search = fn (string $q): array => array_column(
        $this->actingAs($owner)->getJson(runtimeSearchUrl($project, ['q' => $q]))->assertOk()->json('data'),
        'message',
    );

    expect($search('database error'))->toBe(['[runtime] Database ERROR: timeout'])
        ->and($search('100%'))->toBe(['[runtime] cpu at 100% now'])
        ->and($search('user_id'))->toBe(['[runtime] user_id=7'])
        ->and($search('C:\\temp'))->toBe(['[runtime] path C:\\temp'])
        ->and($search('   timeout  '))->toBe(['[runtime] Database ERROR: timeout']);
});

test('process, stream, and deployment_id narrow the lines', function (): void {
    ['owner' => $owner, 'project' => $project, 'deployment' => $deployment] = runtimeSearchProject();
    $previous = Deployment::factory()->for($project)->create(['sequence' => 2]);
    runtimeSearchLine($deployment, 'web out');
    runtimeSearchLine($deployment, 'web err', attributes: ['stream' => LogStream::Stderr]);
    runtimeSearchLine($deployment, 'queue out', attributes: ['process' => 'queue']);
    runtimeSearchLine($previous, 'old web out');
    $foreign = Deployment::factory()->create(['sequence' => 1]);

    $messages = fn (array $query): array => array_column(
        $this->actingAs($owner)->getJson(runtimeSearchUrl($project, $query))->assertOk()->json('data'),
        'message',
    );

    expect($messages(['process' => 'web']))->toEqualCanonicalizing(['[runtime] web out', '[runtime] web err', '[runtime] old web out'])
        ->and($messages(['process' => 'queue']))->toBe(['[runtime] queue out'])
        ->and($messages(['stream' => 'stderr']))->toBe(['[runtime] web err'])
        ->and($messages(['deployment_id' => $previous->id]))->toBe(['[runtime] old web out'])
        ->and($messages(['deployment_id' => $foreign->id]))->toBe([]);
});

// ─── Window ──────────────────────────────────────────────────────────────────

test('since is clamped to the retention and the effective window is echoed', function (): void {
    ['owner' => $owner, 'project' => $project, 'deployment' => $deployment] = runtimeSearchProject();
    runtimeSearchLine($deployment, 'six days ago', minutesAgo: 6 * 24 * 60);

    $this->actingAs($owner)
        ->getJson(runtimeSearchUrl($project, ['since' => now()->subDays(30)->toIso8601String()]))
        ->assertOk()
        ->assertJsonPath('meta.window.since', now()->subDays(7)->toISOString())
        ->assertJsonPath('meta.window.until', now()->toISOString())
        ->assertJsonCount(1, 'data');
});

test('since and until select the lines inside them', function (): void {
    ['owner' => $owner, 'project' => $project, 'deployment' => $deployment] = runtimeSearchProject();
    runtimeSearchLine($deployment, 'inside', minutesAgo: 120);
    runtimeSearchLine($deployment, 'after', minutesAgo: 10);

    $this->actingAs($owner)
        ->getJson(runtimeSearchUrl($project, [
            'since' => now()->subHours(3)->toIso8601String(),
            'until' => now()->subHour()->toIso8601String(),
        ]))
        ->assertOk()
        ->assertJsonPath('data.0.message', '[runtime] inside')
        ->assertJsonCount(1, 'data');
});

test('since and until with an offset select the instants they name', function (): void {
    ['owner' => $owner, 'project' => $project, 'deployment' => $deployment] = runtimeSearchProject();
    runtimeSearchLine($deployment, 'inside', minutesAgo: 120);
    runtimeSearchLine($deployment, 'after', minutesAgo: 10);
    $wib = 'Asia/Jakarta';

    $this->actingAs($owner)
        ->getJson(runtimeSearchUrl($project, [
            'since' => now()->subHours(3)->setTimezone($wib)->toIso8601String(),
            'until' => now()->subHour()->setTimezone($wib)->toIso8601String(),
        ]))
        ->assertOk()
        ->assertJsonPath('meta.window.since', now()->subHours(3)->startOfSecond()->toISOString())
        ->assertJsonPath('data.0.message', '[runtime] inside')
        ->assertJsonCount(1, 'data');
});

test('invalid queries answer 422', function (array $query, string $field): void {
    ['owner' => $owner, 'project' => $project] = runtimeSearchProject();

    $this->actingAs($owner)
        ->getJson(runtimeSearchUrl($project, $query))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'q too long' => fn (): array => [['q' => str_repeat('a', 201)], 'q'],
    'since not a date' => fn (): array => [['since' => 'kemarin'], 'since'],
    'until before since' => fn (): array => [['since' => now()->subHour()->toIso8601String(), 'until' => now()->subHours(2)->toIso8601String()], 'until'],
    'window over 7 days' => fn (): array => [['until' => now()->addDays(2)->toIso8601String(), 'since' => now()->subDays(6)->toIso8601String()], 'since'],
    'process not a name' => fn (): array => [['process' => 'Web Server'], 'process'],
    'unknown stream' => fn (): array => [['stream' => 'debug'], 'stream'],
    'deployment not a uuid' => fn (): array => [['deployment_id' => '42'], 'deployment_id'],
    'per_page zero' => fn (): array => [['per_page' => 0], 'per_page'],
    'per_page over 200' => fn (): array => [['per_page' => 201], 'per_page'],
    'include_probes not a bool' => fn (): array => [['include_probes' => 'maybe'], 'include_probes'],
]);

// ─── Cursor ──────────────────────────────────────────────────────────────────

test('the cursor walks older pages on recorded_at desc, id desc, also within one second', function (): void {
    ['owner' => $owner, 'project' => $project, 'deployment' => $deployment] = runtimeSearchProject();
    $at = CarbonImmutable::now()->subMinutes(2);
    $ids = [];
    foreach (range(1, 5) as $index) {
        $ids[] = runtimeSearchLine($deployment, "same second {$index}", attributes: ['recorded_at' => $at])->id;
    }
    $ids[] = runtimeSearchLine($deployment, 'newest', minutesAgo: 1)->id;

    $seen = [];
    $cursor = null;
    do {
        $page = $this->actingAs($owner)
            ->getJson(runtimeSearchUrl($project, ['per_page' => 2, ...($cursor === null ? [] : ['cursor' => $cursor])]))
            ->assertOk();
        $seen = [...$seen, ...array_column($page->json('data'), 'id')];
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    $expected = array_reverse(array_slice($ids, 0, 5));
    array_unshift($expected, $ids[5]);

    expect($seen)->toBe($expected);
});

test('a cursor that is not one the endpoint handed out answers 422 on cursor', function (array $payload): void {
    ['owner' => $owner, 'project' => $project, 'deployment' => $deployment] = runtimeSearchProject();
    runtimeSearchLine($deployment, 'line');
    $cursor = rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

    $this->actingAs($owner)
        ->getJson(runtimeSearchUrl($project, ['cursor' => $cursor]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cursor']);
})->with([
    'no id' => [['recorded_at' => '2026-12-05 08:00:00', '_pointsToNextItems' => true]],
    'no time' => [['id' => 5, '_pointsToNextItems' => true]],
    'time not a date' => [['recorded_at' => 'kemarin sore', 'id' => 5, '_pointsToNextItems' => true]],
    // PHP reads these as times, PostgreSQL does not: only the exact cursor format passes.
    'relative time' => [['recorded_at' => '+1 day', 'id' => 5, '_pointsToNextItems' => true]],
    'unix timestamp' => [['recorded_at' => '@1700000000', 'id' => 5, '_pointsToNextItems' => true]],
    'time of day only' => [['recorded_at' => 'noon', 'id' => 5, '_pointsToNextItems' => true]],
    'ISO 8601 with a zone' => [['recorded_at' => '2026-12-05T08:00:00Z', 'id' => 5, '_pointsToNextItems' => true]],
    'impossible date' => [['recorded_at' => '2026-02-30 08:00:00', 'id' => 5, '_pointsToNextItems' => true]],
    'id not an integer' => [['recorded_at' => '2026-12-05 08:00:00', 'id' => '5 OR 1=1', '_pointsToNextItems' => true]],
    'another column' => [['recorded_at' => '2026-12-05 08:00:00', 'id' => 5, 'message' => 'x', '_pointsToNextItems' => true]],
    'no direction' => [['recorded_at' => '2026-12-05 08:00:00', 'id' => 5]],
]);

test('a cursor that is not base64 JSON answers 422 on cursor', function (): void {
    ['owner' => $owner, 'project' => $project] = runtimeSearchProject();

    $this->actingAs($owner)
        ->getJson(runtimeSearchUrl($project, ['cursor' => '!!not-a-cursor!!']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cursor']);
});

// ─── Errors ──────────────────────────────────────────────────────────────────

test('a cancelled search query answers LOG_SEARCH_TOO_BROAD', function (): void {
    ['owner' => $owner, 'project' => $project] = runtimeSearchProject();
    // What PostgreSQL raises when statement_timeout fires, on any driver.
    DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
        if (str_contains($sql, 'from "deployment_logs"') && str_contains($sql, '"runtime"')) {
            throw new QueryException(DB::getName(), $sql, $bindings, new class('canceling statement due to statement timeout') extends PDOException
            {
                protected $code = LogSearchTooBroadException::QUERY_CANCELED_SQLSTATE;
            });
        }
    });

    $this->actingAs($owner)
        ->getJson(runtimeSearchUrl($project, ['q' => 'error']))
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => 'Pencarian ini terlalu luas untuk diselesaikan. Persempit rentang waktunya, misalnya 24 jam, atau tambah kata kunci yang lebih khas.',
            'code' => 'LOG_SEARCH_TOO_BROAD',
            'suggested_window_hours' => 24,
        ]);
});

test('a date-time the database cannot read answers 422 on cursor, not 500', function (string $sqlstate): void {
    ['owner' => $owner, 'project' => $project] = runtimeSearchProject();
    // What PostgreSQL raises for an unreadable date-time, on any driver.
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($sqlstate): void {
        if (str_contains($sql, 'from "deployment_logs"') && str_contains($sql, '"runtime"')) {
            throw new QueryException(DB::getName(), $sql, $bindings, new class($sqlstate) extends PDOException
            {
                public function __construct(string $sqlstate)
                {
                    parent::__construct('invalid input syntax for type timestamp with time zone');
                    $this->code = $sqlstate;
                }
            });
        }
    });

    $this->actingAs($owner)
        ->getJson(runtimeSearchUrl($project))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cursor']);
})->with(['invalid_datetime_format' => '22007', 'datetime_field_overflow' => '22008']);

test('PostgreSQL cancels a search past the statement timeout and the API answers LOG_SEARCH_TOO_BROAD', function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('statement_timeout exists only on PostgreSQL.');
    }

    ['owner' => $owner, 'project' => $project, 'deployment' => $deployment] = runtimeSearchProject();
    DB::statement(
        "INSERT INTO deployment_logs (deployment_id, project_id, runtime, sequence, stream, message, recorded_at)
         SELECT ?, ?, true, n, 'stdout', '[runtime] line ' || n || repeat(' padding', 20), now() - interval '1 minute'
         FROM generate_series(1, 200000) AS n",
        [$deployment->id, $project->id],
    );
    config(['sakala.runtime_log_search.timeout_ms' => 1]);

    $this->actingAs($owner)
        ->getJson(runtimeSearchUrl($project, ['q' => 'does not occur anywhere']))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'LOG_SEARCH_TOO_BROAD');
});

test('more searches than the limit answer 429 with Retry-After', function (): void {
    config(['sakala.rate_limits.log_search' => 2]);
    ['owner' => $owner, 'project' => $project] = runtimeSearchProject();

    $this->actingAs($owner)->getJson(runtimeSearchUrl($project))->assertOk();
    $this->actingAs($owner)->getJson(runtimeSearchUrl($project))->assertOk();
    $this->actingAs($owner)->getJson(runtimeSearchUrl($project))
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');
});
