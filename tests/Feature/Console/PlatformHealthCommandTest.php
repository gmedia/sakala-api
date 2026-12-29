<?php

declare(strict_types=1);

use App\Actions\Abuse\SubmitSuspensionAppealAction;
use App\Actions\Edge\GetEdgeRouteTableAction;
use App\Actions\Usage\MeterUsageAction;
use App\Actions\Usage\MeterUsageDayAction;
use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportSource;
use App\Enums\AbuseReportStatus;
use App\Enums\AgentAuthStatus;
use App\Enums\AgentNodeStatus;
use App\Models\AbuseReport;
use App\Models\AgentNode;
use App\Models\EdgeToken;
use App\Models\Project;
use App\Services\Database\DatabaseExportStorage;
use App\Support\System\SchedulerHeartbeat;
use App\Support\Usage\UsageDay;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/*
 * Contract test for `platform:health --json` (docs/PLATFORM_HEALTH.md). The
 * alert script in sakala-deployment reads this line, so its shape may only
 * grow within a schema version.
 */

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->freezeSecond();
    config([
        'queue.default' => 'database',
        'queue.connections.database.retry_after' => 90,
        'sakala.agent.offline_after_seconds' => 60,
        'sakala.edge.routes_cache_seconds' => 0,
        'sakala.edge.stale_after_seconds' => 300,
        'sakala.project.default_domain' => 'sakala.app',
    ]);
    app(SchedulerHeartbeat::class)->record();
});

function expectPlatformHealthSchema(string $json): void
{
    $schema = json_decode((string) file_get_contents(base_path('docs/schemas/platform-health-v1.json')), flags: JSON_THROW_ON_ERROR);
    $error = (new Validator)->validate(json_decode($json, flags: JSON_THROW_ON_ERROR), $schema)->error();

    expect($error === null ? null : (new ErrorFormatter)->format($error))->toBeNull();
}

/**
 * Runs the command, checks the line against the schema, and returns the exit
 * code with the decoded report.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function platformHealth(): array
{
    $exitCode = Artisan::call('platform:health', ['--json' => true]);
    $stdout = Artisan::output();

    expect(substr_count($stdout, "\n"))->toBe(1, "stdout must be exactly one line, got: {$stdout}")
        ->and(str_ends_with($stdout, "\n"))->toBeTrue();
    expectPlatformHealthSchema($stdout);

    return [$exitCode, json_decode($stdout, true, flags: JSON_THROW_ON_ERROR)];
}

/** A row of the `jobs` table that became ready `$age` seconds ago. */
function queuedJob(int $age, ?int $reservedAge = null, string $queue = 'default'): void
{
    $now = now()->getTimestamp();

    DB::table('jobs')->insert([
        'queue' => $queue,
        'payload' => '{"email":"job-payload@example.test"}',
        'attempts' => 0,
        'reserved_at' => $reservedAge === null ? null : $now - $reservedAge,
        'available_at' => $now - $age,
        'created_at' => $now - $age - 10_000,
    ]);
}

function failedJob(int $age): void
{
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'database',
        'queue' => 'default',
        'payload' => '{"email":"job-payload@example.test"}',
        'exception' => 'RuntimeException: job-payload@example.test',
        'failed_at' => now()->subSeconds($age),
    ]);
}

/** @param  array<string, mixed>  $attributes */
function healthEdge(string $name, array $attributes = []): EdgeToken
{
    $token = EdgeToken::query()->create([
        'name' => $name,
        'token_hash' => EdgeToken::hash(Str::random(EdgeToken::TOKEN_LENGTH)),
        'token_prefix' => Str::random(EdgeToken::PREFIX_LENGTH),
    ]);
    $token->forceFill([
        'last_used_at' => now(),
        'last_applied_revision' => app(GetEdgeRouteTableAction::class)->handle()->revision,
        'last_status' => EdgeToken::STATUS_OK,
        'status_since' => now()->subDay(),
        ...$attributes,
    ])->save();

    return $token;
}

test('a healthy platform reports ok on every check and exits 0', function (): void {
    AgentNode::factory()->create(['last_seen_at' => now()->subSeconds(60)]);
    healthEdge('edge-1');
    queuedJob(600);

    [$exitCode, $report] = platformHealth();

    expect($exitCode)->toBe(0)
        ->and($report)->toBe([
            'schema_version' => 1,
            'status' => 'ok',
            'checked_at' => now()->toIso8601ZuluString(),
            'checks' => [
                'agent_nodes' => ['status' => 'ok', 'monitored' => 1, 'offline_after_seconds' => 60, 'offline' => []],
                'edges' => ['status' => 'ok', 'monitored' => 1, 'unhealthy' => []],
                'queue' => ['status' => 'ok', 'oldest_waiting_seconds' => 600, 'max_waiting_seconds' => 600, 'failed_last_hour' => 0],
                'scheduler' => ['status' => 'ok', 'last_heartbeat_at' => now()->toIso8601ZuluString(), 'age_seconds' => 0, 'stale_after_seconds' => 300],
                'custom_domains' => ['status' => 'skipped', 'hostnames' => []],
                'usage_metering' => ['status' => 'skipped', 'usage_last_metered_day' => null, 'expected_day' => null],
                'realtime' => ['status' => 'skipped', 'reachable' => null],
                'abuse_reports' => ['status' => 'skipped', 'open' => 0, 'urgent' => 0, 'urgent_reports' => []],
                'database_exports' => ['status' => 'skipped', 'readable' => null, 'files' => null, 'overdue' => null],
            ],
        ]);
});

test('an installation without nodes, Edges, or jobs is healthy', function (): void {
    [$exitCode, $report] = platformHealth();

    expect($exitCode)->toBe(0)
        ->and($report['status'])->toBe('ok')
        ->and($report['checks']['queue']['oldest_waiting_seconds'])->toBeNull();
});

test('a node past the heartbeat window is a problem even before the scheduler marks it offline', function (): void {
    AgentNode::factory()->create(['name' => 'runtime-1', 'status' => AgentNodeStatus::Ready, 'last_seen_at' => now()->subSeconds(61)]);
    AgentNode::factory()->create(['name' => 'runtime-2', 'last_seen_at' => now()]);

    [$exitCode, $report] = platformHealth();

    // The exit code says the checks ran, not that all is well.
    expect($exitCode)->toBe(0)
        ->and($report['status'])->toBe('problem')
        ->and($report['checks']['agent_nodes'])->toBe([
            'status' => 'problem',
            'monitored' => 2,
            'offline_after_seconds' => 60,
            'offline' => [[
                'name' => 'runtime-1',
                'status' => 'ready',
                'last_seen_at' => now()->subSeconds(61)->toIso8601ZuluString(),
                'last_seen_age_seconds' => 61,
            ]],
        ]);
});

test('nodes that never connected or whose credential is not active are not monitored', function (): void {
    AgentNode::factory()->create(['last_seen_at' => null]);
    AgentNode::factory()->create(['last_seen_at' => now()->subDay(), 'auth_status' => AgentAuthStatus::Revoked]);
    AgentNode::factory()->create(['last_seen_at' => now()->subDay(), 'auth_status' => AgentAuthStatus::Suspended]);

    [, $report] = platformHealth();

    expect($report['checks']['agent_nodes'])->toMatchArray(['status' => 'ok', 'monitored' => 0, 'offline' => []]);
});

test('an unhealthy Edge is reported by the rules of edge:check-health, without changing its alert state', function (): void {
    $stale = healthEdge('edge-1', ['last_used_at' => now()->subSeconds(420)]);
    healthEdge('edge-2');
    healthEdge('edge-new', ['last_used_at' => null]);
    healthEdge('edge-revoked', ['last_used_at' => now()->subDay(), 'revoked_at' => now()]);

    [$exitCode, $report] = platformHealth();

    expect($exitCode)->toBe(0)
        ->and($report['checks']['edges'])->toBe([
            'status' => 'problem',
            'monitored' => 2,
            'unhealthy' => [[
                'name' => 'edge-1',
                'reasons' => ['stale'],
                'unhealthy_since' => now()->subSeconds(120)->toIso8601ZuluString(),
                'last_seen_at' => now()->subSeconds(420)->toIso8601ZuluString(),
            ]],
        ])
        ->and($stale->fresh()->unhealthy_since)->toBeNull();
});

test('an Edge behind the current route table or reporting a failure is unhealthy', function (): void {
    $long = now()->subMinutes(10);
    // On the current revision again; edge:check-health has not cleared the mark yet.
    healthEdge('edge-current', ['revision_mismatch_since' => $long]);
    healthEdge('edge-behind', ['revision_mismatch_since' => $long, 'last_applied_revision' => str_repeat('a', 64)]);
    healthEdge('edge-failing', ['last_status' => 'caddy_reload_failed', 'status_since' => $long]);

    $edges = platformHealth()[1]['checks']['edges'];

    expect($edges['monitored'])->toBe(3)
        ->and(array_column($edges['unhealthy'], 'reasons', 'name'))->toBe([
            'edge-behind' => ['revision_behind'],
            'edge-failing' => ['status'],
        ]);
});

test('a job ready for more than ten minutes is a problem on any queue', function (): void {
    queuedJob(5);
    queuedJob(601, queue: 'learn');

    [, $report] = platformHealth();

    expect($report['checks']['queue'])->toMatchArray(['status' => 'problem', 'oldest_waiting_seconds' => 601]);
});

test('delayed jobs and jobs being worked on are not waiting', function (): void {
    queuedJob(-3600);
    queuedJob(900, reservedAge: 30);

    [, $report] = platformHealth();

    expect($report['checks']['queue'])->toMatchArray(['status' => 'ok', 'oldest_waiting_seconds' => null]);
});

test('a job whose worker died is waiting again', function (): void {
    queuedJob(900, reservedAge: 90);

    [, $report] = platformHealth();

    expect($report['checks']['queue'])->toMatchArray(['status' => 'problem', 'oldest_waiting_seconds' => 900]);
});

test('jobs that failed in the last hour are a problem, older ones are not', function (): void {
    failedJob(3601);
    expect(platformHealth()[1]['checks']['queue'])->toMatchArray(['status' => 'ok', 'failed_last_hour' => 0]);

    failedJob(3600);
    failedJob(5);
    expect(platformHealth()[1]['checks']['queue'])->toMatchArray(['status' => 'problem', 'failed_last_hour' => 2]);
});

test('the queue check is skipped on a driver it cannot measure, but still sees failed jobs', function (): void {
    config(['queue.default' => 'sync']);
    [$exitCode, $report] = platformHealth();

    expect($exitCode)->toBe(0)
        ->and($report['status'])->toBe('ok')
        ->and($report['checks']['queue'])->toMatchArray(['status' => 'skipped', 'oldest_waiting_seconds' => null, 'failed_last_hour' => 0]);

    failedJob(5);
    expect(platformHealth()[1]['checks']['queue']['status'])->toBe('problem');

    config(['queue.failed.driver' => 'null']);
    expect(platformHealth()[1]['checks']['queue'])->toMatchArray(['status' => 'skipped', 'failed_last_hour' => null]);
});

test('a Reverb that does not answer is a problem of its own, not of the queue', function (): void {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.options.host' => 'reverb',
        'broadcasting.connections.reverb.options.port' => 8080,
        'broadcasting.connections.reverb.options.scheme' => 'http',
    ]);
    $answer = Http::response(['health' => 'OK']);
    Http::preventStrayRequests();
    Http::fake(['http://reverb:8080/up' => function () use (&$answer) {
        return $answer;
    }]);

    expect(platformHealth()[1]['checks']['realtime'])->toBe(['status' => 'ok', 'reachable' => true]);

    foreach ([Http::failedConnection(), Http::response('', 503)] as $answer) {
        [$exitCode, $report] = platformHealth();

        expect($exitCode)->toBe(0)
            ->and($report['status'])->toBe('problem')
            ->and($report['checks']['realtime'])->toBe(['status' => 'problem', 'reachable' => false])
            ->and($report['checks']['queue']['status'])->toBe('ok');
    }
});

test('a new phishing or malware report, or a detector finding, is a problem until an admin takes it', function (): void {
    enableAbuseReports();
    $project = Project::factory()->create(['slug' => 'toko-palsu']);
    $phishing = AbuseReport::factory()->about($project)->from('Rani', 'rani@example.test')->create();
    AbuseReport::factory()->create(['category' => AbuseReportCategory::Spam]);
    AbuseReport::factory()->closed()->create();
    $mining = AbuseReport::factory()->about($project)->create(['source' => AbuseReportSource::DetectorCpu, 'category' => AbuseReportCategory::Mining, 'created_at' => now()->subHour()]);

    [$exitCode, $report] = platformHealth();

    expect($exitCode)->toBe(0)
        ->and($report['checks']['abuse_reports'])->toMatchArray(['status' => 'problem', 'open' => 3, 'urgent' => 2])
        ->and($report['checks']['abuse_reports']['urgent_reports'])->toBe(array_map(static fn (AbuseReport $report): array => [
            'id' => $report->id,
            'reference' => $report->reference,
            'category' => $report->category->value,
            'source' => $report->source->value,
            'project_slug' => 'toko-palsu',
            'received_at' => $report->created_at->toIso8601ZuluString(),
        ], [$mining, $phishing]))
        ->and(json_encode($report))->not->toContain('rani')->not->toContain('masuk')->not->toContain('https');

    AbuseReport::query()->update(['status' => AbuseReportStatus::Triaging]);
    expect(platformHealth()[1]['checks']['abuse_reports'])->toMatchArray(['status' => 'ok', 'open' => 4, 'urgent' => 0, 'urgent_reports' => []]);
});

test('an appeal nobody has opened is a problem, as an urgent report is', function (): void {
    enableAbuseReports();
    $project = suspendedProject(adminApiAdmin(), Project::factory()->create());
    app(SubmitSuspensionAppealAction::class)->handle($project->user, $project, 'Tolong ditinjau.');

    $check = platformHealth()[1]['checks']['abuse_reports'];

    expect($check)->toMatchArray(['status' => 'problem', 'urgent' => 1])
        ->and($check['urgent_reports'][0])->toMatchArray(['source' => 'appeal', 'project_slug' => $project->slug])
        ->and(json_encode($check))->not->toContain('ditinjau');
});

test('the scheduler is a problem once its heartbeat is older than five minutes', function (): void {
    $recordedAt = now()->toIso8601ZuluString();
    $this->travel(300)->seconds();
    expect(platformHealth()[1]['checks']['scheduler'])->toMatchArray(['status' => 'ok', 'age_seconds' => 300]);

    $this->travel(1)->seconds();
    expect(platformHealth()[1]['checks']['scheduler'])->toMatchArray(['status' => 'problem', 'age_seconds' => 301, 'last_heartbeat_at' => $recordedAt]);

    $this->artisan('platform:heartbeat')->assertSuccessful();
    expect(platformHealth()[1]['checks']['scheduler'])->toMatchArray(['status' => 'ok', 'age_seconds' => 0]);
});

test('a scheduler that never recorded a heartbeat is a problem', function (): void {
    Cache::forget(SchedulerHeartbeat::CACHE_KEY);

    [$exitCode, $report] = platformHealth();

    expect($exitCode)->toBe(0)
        ->and($report['checks']['scheduler'])->toMatchArray(['status' => 'problem', 'last_heartbeat_at' => null, 'age_seconds' => null]);
});

test('the custom domains are the ones in the Edge route table', function (): void {
    config(['sakala.custom_domains.enabled' => true]);
    [$project] = idleSleepProject(idleSleepNode());
    projectDomain($project, ['hostname' => 'www.contoh.ac.id'], verified: true);
    projectDomain($project, ['hostname' => 'pending.contoh.ac.id']);

    [, $report] = platformHealth();

    expect($report['checks']['custom_domains'])->toBe(['status' => 'ok', 'hostnames' => ['www.contoh.ac.id']]);
});

test('a check that cannot run reads error, exits 1, keeps the others, and reveals nothing', function (): void {
    Exceptions::fake();
    config(['queue.connections.database.connection' => 'missing-secret-connection']);
    AgentNode::factory()->create(['last_seen_at' => now()]);

    [$exitCode, $report] = platformHealth();

    expect($exitCode)->toBe(1)
        ->and($report['status'])->toBe('problem')
        ->and($report['checks']['queue'])->toBe(['status' => 'error'])
        ->and($report['checks']['agent_nodes']['status'])->toBe('ok')
        ->and(json_encode($report))->not->toContain('missing-secret-connection');
    Exceptions::assertReportedCount(1);
});

test('nothing personal or secret reaches the report', function (): void {
    $node = AgentNode::factory()->create([
        'last_seen_at' => now()->subHour(),
        'hostname' => '10.20.30.40',
        'edge_address_override' => '10.20.30.41',
        'metadata' => ['ip' => '10.20.30.42'],
    ]);
    $edge = healthEdge('edge-1', ['last_used_at' => now()->subHour()]);
    queuedJob(5000);
    failedJob(5);

    Artisan::call('platform:health', ['--json' => true]);
    $json = Artisan::output();
    Artisan::call('platform:health');
    $text = Artisan::output();

    foreach ([$json, $text] as $output) {
        expect($output)->toContain('edge-1')
            ->not->toContain('10.20.30.')
            ->not->toContain('@')
            ->not->toContain($node->token_hash)
            ->not->toContain($node->token_prefix)
            ->not->toContain($edge->token_hash)
            ->not->toContain($edge->token_prefix);
    }
});

test('the documented example matches the schema', function (): void {
    preg_match('/```json\n(?<json>.+?)\n```/s', (string) file_get_contents(base_path('docs/PLATFORM_HEALTH.md')), $match);

    expectPlatformHealthSchema($match['json']);
});

test('the scheduler heartbeat runs every minute without a mutex that could outlive a killed run', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'platform:heartbeat'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeFalse()
        ->and($event->onOneServer)->toBeFalse();
});

test('usage metering is skipped while off, and a problem once the expected day was not metered', function (): void {
    $check = static fn (): array => platformHealth()[1]['checks']['usage_metering'];
    expect($check())->toBe(['status' => 'skipped', 'usage_last_metered_day' => null, 'expected_day' => null]);

    config(['sakala.usage_metering.enabled' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-12-22 19:59:59', 'UTC'));
    expect($check())->toBe(['status' => 'ok', 'usage_last_metered_day' => null, 'expected_day' => '2026-12-21']);

    // Collecting began on the 22nd, which has until 03.00 WIB to be metered.
    $node = idleSleepNode();
    usageCapacityDay($node);
    expect($check()['status'])->toBe('ok');
    $this->travel(1)->seconds();
    app(SchedulerHeartbeat::class)->record();
    expect($check())->toBe(['status' => 'problem', 'usage_last_metered_day' => null, 'expected_day' => '2026-12-22']);

    app(MeterUsageAction::class)->handle();
    expect($check())->toBe(['status' => 'ok', 'usage_last_metered_day' => '2026-12-22', 'expected_day' => '2026-12-22']);

    // Looked at while it was running does not count as metered.
    usageCapacityDay($node, '2026-12-23');
    app(MeterUsageDayAction::class)->handle(UsageDay::fromDate('2026-12-23'), force: true);
    $this->travel(1)->days();
    expect($check())->toBe(['status' => 'problem', 'usage_last_metered_day' => '2026-12-22', 'expected_day' => '2026-12-23']);
});

test('an older unmetered day is a problem, a day while metering was off is not', function (): void {
    config(['sakala.usage_metering.enabled' => true]);
    $node = idleSleepNode();
    usageCapacityDay($node);
    $this->travelTo(CarbonImmutable::parse('2026-12-22 21:00:00', 'UTC'));
    app(MeterUsageAction::class)->handle();

    // Off on the 23rd and 24th, on again since the 25th.
    usageCapacityDay($node, '2026-12-25');
    $this->travelTo(CarbonImmutable::parse('2026-12-24 21:00:00', 'UTC'));
    expect(platformHealth()[1]['checks']['usage_metering']['status'])->toBe('ok');

    $this->travelTo(CarbonImmutable::parse('2026-12-26 21:00:00', 'UTC'));
    usageCapacityDay($node, '2026-12-26');
    app(MeterUsageDayAction::class)->handle(UsageDay::fromDate('2026-12-26'));
    expect(platformHealth()[1]['checks']['usage_metering'])->toBe(['status' => 'problem', 'usage_last_metered_day' => '2026-12-26', 'expected_day' => '2026-12-26']);
});

test('a database export that outlived its time, or a bucket that cannot be read, is a problem', function (): void {
    expect(platformHealth()[1]['checks']['database_exports'])->toBe(['status' => 'skipped', 'readable' => null, 'files' => null, 'overdue' => null]);

    $bucket = enableDatabaseExports();
    $bucket->keys[DatabaseExportStorage::newKey(now()->subHour()->toImmutable())] = true;
    expect(platformHealth()[1]['checks']['database_exports'])->toBe(['status' => 'ok', 'readable' => true, 'files' => 1, 'overdue' => 0]);

    // Also with the feature off: the file is still there.
    config()->set('sakala.database_exports.enabled', false);
    $overdue = DatabaseExportStorage::newKey(now()->subHours(3)->toImmutable());
    $bucket->keys[$overdue] = true;
    $bucket->keys['something-else'] = true;
    $report = platformHealth()[1];
    expect($report['status'])->toBe('problem')
        ->and($report['checks']['database_exports'])->toBe(['status' => 'problem', 'readable' => true, 'files' => 3, 'overdue' => 2])
        ->and(json_encode($report))->not->toContain($overdue);

    $bucket->down = true;
    expect(platformHealth()[1]['checks']['database_exports'])->toBe(['status' => 'problem', 'readable' => false, 'files' => null, 'overdue' => null]);
});
