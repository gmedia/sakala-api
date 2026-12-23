<?php

declare(strict_types=1);

use App\Actions\Agent\RecordWorkloadMetricsAction;
use App\Data\Deployment\DeploymentSettingsData;
use App\Data\Deployment\WorkerProcessData;
use App\Enums\AgentCommandType;
use App\Enums\DeploymentStatus;
use App\Http\Requests\Api\V1\Agent\AgentHeartbeatRequest;
use App\Models\AgentCommand;
use App\Models\Deployment;
use App\Models\ProjectMetricMinute;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const METRICS_NOW = '2026-11-18 10:30:20';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(METRICS_NOW, 'UTC'));
});

/** @param array<string, mixed> $overrides */
function metricSample(string $projectId, string $deploymentId, array $overrides = []): array
{
    return [
        'project_id' => $projectId,
        'deployment_id' => $deploymentId,
        'replica' => 0,
        'sampled_at' => now()->subSeconds(5)->toIso8601ZuluString(),
        'cpu_percent' => 12.5,
        'memory_bytes' => 100 * 1024 * 1024,
        'memory_limit_bytes' => 512 * 1024 * 1024,
        'restart_count' => 0,
        ...$overrides,
    ];
}

/** Payload whose metric list is replaced outright, not merged. */
function metricsPayload(array $items): array
{
    $payload = heartbeatPayload(['capabilities' => ['docker-runtime', 'workload-metrics']]);
    $payload['metadata']['workloads']['metrics'] = $items;
    $payload['metadata']['detail_counts']['metrics'] = count($items);

    return $payload;
}

function sendMetrics(mixed $test, $node, array $items): TestResponse
{
    return $test->withHeaders(idleSleepHeaders($node))
        ->postJson('/api/agent/v1/heartbeat', metricsPayload($items));
}

/**
 * The DeployProject command that recorded which workers the deployment runs.
 *
 * @param  array<string, int>  $workers  Replicas by name.
 */
function recordWorkers(Deployment $deployment, array $workers): void
{
    AgentCommand::factory()->create([
        'project_id' => $deployment->project_id,
        'deployment_id' => $deployment->id,
        'agent_node_id' => $deployment->agent_node_id,
        'type' => AgentCommandType::DeployProject,
        'payload' => ['processes' => array_map(
            static fn (string $name, int $replicas): array => (new WorkerProcessData($name, 'php artisan queue:work', $replicas))->toPayload(),
            array_keys($workers),
            $workers,
        )],
    ]);
}

test('a sample of the served deployment is stored as a minute row', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    sendMetrics($this, $node, [
        metricSample($project->id, $deployment->id, ['replica' => 1, 'cpu_percent' => 150.5, 'restart_count' => 2]),
    ])->assertOk();

    $row = ProjectMetricMinute::query()->sole();

    expect($row->project_id)->toBe($project->id)
        ->and($row->deployment_id)->toBe($deployment->id)
        ->and($row->replica)->toBe(1)
        ->and($row->bucket->toDateTimeString())->toBe('2026-11-18 10:30:00')
        ->and($row->sample_count)->toBe(1)
        // A percent of one core: more than 100 on a busy multi-core container.
        ->and($row->cpu_percent_sum)->toBe(150.5)
        ->and($row->cpu_percent_max)->toBe(150.5)
        ->and($row->memory_bytes_sum)->toBe(100 * 1024 * 1024)
        ->and($row->memory_limit_bytes)->toBe(512 * 1024 * 1024)
        ->and($row->restart_count)->toBe(2)
        ->and($row->last_sampled_at->toDateTimeString())->toBe('2026-11-18 10:30:15');
});

test('a worker replica has its own row next to the web replica of the same index', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    recordWorkers($deployment, ['mailer' => 1, 'queue' => 1]);
    $sample = fn (int $second, array $overrides = []): array => metricSample($project->id, $deployment->id, ['sampled_at' => "2026-11-18T10:29:{$second}Z", ...$overrides]);

    foreach ([10, 20] as $second) {
        sendMetrics($this, $node, [
            $sample($second, ['cpu_percent' => 10]),
            $sample($second, ['process' => 'queue', 'cpu_percent' => 90]),
            $sample($second, ['process' => 'mailer', 'cpu_percent' => 50]),
        ])->assertOk();
    }

    // A repeat counts for neither process.
    sendMetrics($this, $node, [$sample(20, ['cpu_percent' => 10]), $sample(20, ['process' => 'queue', 'cpu_percent' => 90])])->assertOk();

    expect(ProjectMetricMinute::query()->orderBy('process')->get(['process', 'replica', 'sample_count', 'cpu_percent_sum'])->toArray())->toBe([
        ['process' => 'mailer', 'replica' => 0, 'sample_count' => 2, 'cpu_percent_sum' => 100.0],
        ['process' => 'queue', 'replica' => 0, 'sample_count' => 2, 'cpu_percent_sum' => 180.0],
        ['process' => 'web', 'replica' => 0, 'sample_count' => 2, 'cpu_percent_sum' => 20.0],
    ]);
});

test('a sample whose process is a reserved name is dropped, not merged into web', function (string $process): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    sendMetrics($this, $node, [
        metricSample($project->id, $deployment->id),
        metricSample($project->id, $deployment->id, ['process' => $process, 'cpu_percent' => 900, 'sampled_at' => now()->toIso8601ZuluString()]),
    ])->assertOk();

    expect(ProjectMetricMinute::query()->sole())
        ->process->toBe('web')
        ->sample_count->toBe(1)
        ->cpu_percent_max->toBe(12.5);
})->with([
    'web', 'release', 'job',
    // TrimStrings runs before validation.
    'trailing space' => 'web ', 'trailing newline' => "web\n", 'leading tab' => "\tjob",
]);

test('a reserved name in other letter case is no process name and rejects the heartbeat', function (string $process): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    sendMetrics($this, $node, [
        metricSample($project->id, $deployment->id),
        metricSample($project->id, $deployment->id, ['process' => $process]),
    ])->assertUnprocessable()->assertJsonValidationErrors('metadata.workloads.metrics.1.process');

    expect(ProjectMetricMinute::query()->count())->toBe(0);
})->with(['Web', 'WEB', 'Release', 'JOB', 'trailing space' => 'Web ']);

test('worker names the deployment was not deployed with add no rows, in one heartbeat or over many', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    [$plain, $withoutWorkers] = idleSleepProject($node);
    recordWorkers($deployment, ['queue' => 1]);

    foreach (range(1, 3) as $round) {
        $this->travel(1)->minutes();

        sendMetrics($this, $node, [
            metricSample($project->id, $deployment->id),
            metricSample($project->id, $deployment->id, ['process' => 'queue']),
            // Another deployment's worker is not this one's.
            metricSample($plain->id, $withoutWorkers->id, ['process' => 'queue']),
            ...array_map(
                fn (int $index): array => metricSample($project->id, $deployment->id, ['process' => "made-up-{$round}-{$index}"]),
                range(1, 200),
            ),
        ])->assertOk();
    }

    expect(ProjectMetricMinute::query()->where('deployment_id', $deployment->id)->orderBy('process')->pluck('process')->countBy()->all())
        ->toBe(['queue' => 3, 'web' => 3])
        ->and(ProjectMetricMinute::query()->where('deployment_id', $withoutWorkers->id)->count())->toBe(0);
});

test('a worker replica the deployment was not deployed with adds no row', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    recordWorkers($deployment, ['mailer' => 0, 'queue' => 2]);

    sendMetrics($this, $node, [
        metricSample($project->id, $deployment->id, ['process' => 'mailer']),
        ...array_map(
            fn (int $replica): array => metricSample($project->id, $deployment->id, ['process' => 'queue', 'replica' => $replica]),
            range(0, 50),
        ),
    ])->assertOk();

    expect(ProjectMetricMinute::query()->orderBy('replica')->get(['process', 'replica'])->toArray())->toBe([
        ['process' => 'queue', 'replica' => 0],
        ['process' => 'queue', 'replica' => 1],
    ]);
});

test('samples of one minute aggregate within a heartbeat and across heartbeats', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    $minute = CarbonImmutable::parse('2026-11-18 10:29:00', 'UTC');

    sendMetrics($this, $node, [
        metricSample($project->id, $deployment->id, ['sampled_at' => $minute->addSeconds(10)->toIso8601ZuluString(), 'cpu_percent' => 10, 'memory_bytes' => 100, 'restart_count' => 1]),
        metricSample($project->id, $deployment->id, ['sampled_at' => $minute->addSeconds(20)->toIso8601ZuluString(), 'cpu_percent' => 30, 'memory_bytes' => 300, 'memory_limit_bytes' => 1000, 'restart_count' => 1]),
        // Another minute and another replica get their own rows.
        metricSample($project->id, $deployment->id, ['sampled_at' => $minute->addSeconds(70)->toIso8601ZuluString()]),
        metricSample($project->id, $deployment->id, ['replica' => 1, 'sampled_at' => $minute->addSeconds(20)->toIso8601ZuluString()]),
    ])->assertOk();

    sendMetrics($this, $node, [
        metricSample($project->id, $deployment->id, ['sampled_at' => $minute->addSeconds(30)->toIso8601ZuluString(), 'cpu_percent' => 20, 'memory_bytes' => 200, 'memory_limit_bytes' => null, 'restart_count' => 3]),
    ])->assertOk();

    expect(ProjectMetricMinute::query()->count())->toBe(3);

    $row = ProjectMetricMinute::query()->where('replica', 0)->where('bucket', $minute)->sole();

    expect($row->sample_count)->toBe(3)
        ->and($row->cpu_percent_sum / $row->sample_count)->toBe(20.0)
        ->and($row->cpu_percent_max)->toBe(30.0)
        ->and(intdiv($row->memory_bytes_sum, $row->sample_count))->toBe(200)
        ->and($row->memory_bytes_max)->toBe(300)
        // The newest sample sets the limit, even to "no limit".
        ->and($row->memory_limit_bytes)->toBeNull()
        ->and($row->restart_count)->toBe(3)
        ->and($row->last_sampled_at->toDateTimeString())->toBe('2026-11-18 10:29:30');
});

test('a sample sent again is not counted twice', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    $sample = metricSample($project->id, $deployment->id, ['sampled_at' => '2026-11-18T10:30:05.250Z', 'cpu_percent' => 40]);

    sendMetrics($this, $node, [$sample])->assertOk();
    sendMetrics($this, $node, [$sample])->assertOk();
    // Within one heartbeat too, and an older sample of the same minute.
    sendMetrics($this, $node, [$sample, $sample, metricSample($project->id, $deployment->id, ['sampled_at' => '2026-11-18T10:30:01Z'])])->assertOk();

    $row = ProjectMetricMinute::query()->sole();

    expect($row->sample_count)->toBe(1)
        ->and($row->cpu_percent_sum)->toBe(40.0);
});

test('samples for anything the node does not serve are ignored without failing the heartbeat', function (): void {
    $node = idleSleepNode();
    $other = idleSleepNode(['token_hash' => hash_hmac('sha256', 'other-token', (string) config('app.key'))]);
    [$served, $servedDeployment] = idleSleepProject($node);
    [$elsewhere, $elsewhereDeployment] = idleSleepProject($other);
    [$redeployed, $old] = idleSleepProject($node);
    $current = Deployment::factory()->for($redeployed)->create([
        'agent_node_id' => $node->id,
        'status' => DeploymentStatus::Succeeded,
        'sequence' => 2,
        'finished_at' => now()->subMinute(),
    ]);
    $redeployed->update(['active_deployment_id' => $current->id]);
    [, $mismatchedDeployment] = idleSleepProject($node);

    sendMetrics($this, $node, [
        metricSample($served->id, $servedDeployment->id),
        // Another node's workload, a superseded container, a project that
        // does not own the deployment, and IDs the API never issued.
        metricSample($elsewhere->id, $elsewhereDeployment->id),
        metricSample($redeployed->id, $old->id),
        metricSample($served->id, $mismatchedDeployment->id),
        metricSample('0193a7a0-0000-7000-8000-000000000001', '0193a7a0-0000-7000-8000-000000000002'),
    ])->assertOk();

    expect(ProjectMetricMinute::query()->pluck('deployment_id')->all())->toBe([$servedDeployment->id]);
});

test('stale samples are dropped and samples ahead of the API clock count as now', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    sendMetrics($this, $node, [
        metricSample($project->id, $deployment->id, ['sampled_at' => now()->subSeconds(RecordWorkloadMetricsAction::MAX_SAMPLE_AGE_SECONDS + 1)->toIso8601ZuluString()]),
        metricSample($project->id, $deployment->id, ['replica' => 1, 'sampled_at' => now()->addHour()->toIso8601ZuluString()]),
    ])->assertOk();

    $row = ProjectMetricMinute::query()->sole();

    expect($row->replica)->toBe(1)
        ->and($row->bucket->toDateTimeString())->toBe('2026-11-18 10:30:00')
        ->and($row->last_sampled_at->toDateTimeString())->toBe(METRICS_NOW);
});

test('malformed samples reject the heartbeat like the other lists', function (array $override): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);
    $sample = metricSample($project->id, $deployment->id, $override);

    if (array_key_exists('missing', $override)) {
        unset($sample[$override['missing']], $sample['missing']);
    }

    sendMetrics($this, $node, [$sample])->assertUnprocessable();

    expect(ProjectMetricMinute::query()->count())->toBe(0);
})->with([
    'negative cpu' => [['cpu_percent' => -1]],
    'cpu beyond the bound' => [['cpu_percent' => AgentHeartbeatRequest::MAX_REPORTED_CPU_PERCENT + 1]],
    'negative replica' => [['replica' => -1]],
    'fractional memory' => [['memory_bytes' => 1.5]],
    'negative restarts' => [['restart_count' => -1]],
    'not a time' => [['sampled_at' => 'yesterday-ish']],
    'not a uuid' => [['deployment_id' => 'web-1']],
    'limit missing' => [['missing' => 'memory_limit_bytes']],
    'cpu missing' => [['missing' => 'cpu_percent']],
]);

test('the list is bounded', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    sendMetrics($this, $node, array_fill(0, AgentHeartbeatRequest::MAX_METRIC_ITEMS + 1, metricSample($project->id, $deployment->id)))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('metadata.workloads.metrics');
});

test('samples are not kept in the node metadata', function (): void {
    $node = idleSleepNode();
    [$project, $deployment] = idleSleepProject($node);

    sendMetrics($this, $node, [metricSample($project->id, $deployment->id)])->assertOk();

    $metadata = $node->fresh()->metadata;

    expect($metadata['workloads'])->not->toHaveKey('metrics')
        ->and($metadata['detail_counts']['metrics'])->toBe(1);
});

test('a heartbeat without metrics writes no metric rows', function (): void {
    $node = idleSleepNode();
    idleSleepProject($node);

    $this->withHeaders(idleSleepHeaders($node))
        ->postJson('/api/agent/v1/heartbeat', heartbeatPayload())
        ->assertOk();

    expect(ProjectMetricMinute::query()->count())->toBe(0);
});

test('a full list costs one project read, one minute read, and one upsert', function (): void {
    $node = idleSleepNode();
    $items = [];

    foreach (range(1, 20) as $index) {
        [$project, $deployment] = idleSleepProject($node);
        $items[] = metricSample($project->id, $deployment->id);
        $items[] = metricSample($project->id, $deployment->id, ['replica' => 1]);
    }

    $metricQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$metricQueries): void {
        if (str_contains($query->sql, ProjectMetricMinute::TABLE)) {
            $metricQueries++;
        }
    });

    sendMetrics($this, $node, $items)->assertOk();

    expect($metricQueries)->toBe(2)
        ->and(ProjectMetricMinute::query()->count())->toBe(40);
});

test('worker samples cost one more read, whatever the length of the list', function (): void {
    $node = idleSleepNode();
    $items = [];

    foreach (range(1, 20) as $index) {
        [$project, $deployment] = idleSleepProject($node);
        recordWorkers($deployment, ['mailer' => 1, 'queue' => 1]);
        $items[] = metricSample($project->id, $deployment->id);
        $items[] = metricSample($project->id, $deployment->id, ['process' => 'mailer']);
        $items[] = metricSample($project->id, $deployment->id, ['process' => 'queue']);
    }

    $queries = ['metrics' => 0, 'processes' => 0];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries['metrics'] += (int) str_contains($query->sql, ProjectMetricMinute::TABLE);
        $queries['processes'] += (int) str_contains($query->sql, 'processes');
    });

    sendMetrics($this, $node, $items)->assertOk();

    expect($queries)->toBe(['metrics' => 2, 'processes' => 1])
        ->and(ProjectMetricMinute::query()->count())->toBe(60);
});

test('the workers of a deployment are read from the DeployProject index', function (): void {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Reads a PostgreSQL query plan.');
    }

    [, $deployment] = idleSleepProject(idleSleepNode());
    AgentCommand::query()->delete();
    recordWorkers($deployment, ['queue' => 2]);
    // A long-lived deployment of a project that sleeps and wakes all day.
    DB::insert(
        "INSERT INTO agent_commands (id, project_id, deployment_id, type, status, idempotency_key, available_at, created_at, updated_at)
         SELECT gen_random_uuid(), ?, ?, 'SleepProject', 'Succeeded', 'plan-' || n, now(), now(), now() FROM generate_series(1, 5000) n",
        [$deployment->project_id, $deployment->id],
    );
    DB::statement('ANALYZE agent_commands');

    DB::enableQueryLog();
    $replicas = DeploymentSettingsData::recordedWorkerReplicas([$deployment->id]);
    $query = collect(DB::getQueryLog())->sole();
    DB::disableQueryLog();

    $plan = collect(DB::select('EXPLAIN '.$query['query'], $query['bindings']))->pluck('QUERY PLAN')->implode("\n");

    expect($replicas)->toBe([mb_strtolower($deployment->id) => ['queue' => 2]])
        ->and($plan)->toContain('agent_commands_deploy_deployment_id_index');
});
