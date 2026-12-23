<?php

declare(strict_types=1);

use App\Actions\Usage\MeterUsageDayAction;
use App\Actions\Usage\SnapshotStorageUsageAction;
use App\Enums\UsageDayStatus;
use App\Models\MeteredDay;
use App\Models\ProjectUsageDay;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceStorageSample;
use App\Models\WorkspaceUsageDay;
use App\Support\Database\RowLock;
use App\Support\Usage\UsageDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    config(['sakala.usage_metering.enabled' => true]);
    $this->travelTo(CarbonImmutable::parse(USAGE_NIGHT, 'UTC'));
    $this->node = idleSleepNode();
    $this->workspace = teamWorkspace(User::factory()->create());
    [$this->project, $this->deployment] = usageProject($this->node, $this->workspace);
    usageCapacityDay($this->node);
    metricHourRow($this->deployment, '2026-12-22 10:00:00');
});

function meterUsageDay(bool $force = false): MeteredDay
{
    return app(MeterUsageDayAction::class)->handle(UsageDay::fromDate(USAGE_DAY), $force);
}

test('two runs of a new day are serialised, and the second finds it done', function (): void {
    $blocked = whileTransactionHoldsLocks(fn () => meterUsageDay(), fn () => meterUsageDay());

    expect($blocked->getMessage())->toContain('insert into "usage_days"');

    meterUsageDay();
    expect(MeteredDay::query()->sole()->status)->toBe(UsageDayStatus::Metered)
        ->and(ProjectUsageDay::query()->sole()->web_container_minutes)->toBe(60)
        ->and(WorkspaceUsageDay::query()->sole()->web_container_minutes)->toBe(60);
});

test('two runs of a day that has a row wait on that row', function (): void {
    meterUsageDay();

    $blocked = whileTransactionHoldsLocks(fn () => meterUsageDay(force: true), fn () => meterUsageDay(force: true));

    expect(lockTimeoutTable($blocked))->toBe('usage_days');
    meterUsageDay(force: true);
    expect(ProjectUsageDay::query()->count())->toBe(1)->and(WorkspaceUsageDay::query()->count())->toBe(1);
});

test('metering waits for a workspace being deleted, and then leaves it out', function (): void {
    $id = $this->workspace->id;

    $blocked = whileTransactionHoldsLocks(
        function () use ($id): void {
            // As every deletion does: the row first, then what hangs on it.
            Workspace::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->project->newQuery()->whereKey($this->project->id)->update(['workspace_id' => null, 'deleted_at' => now()]);
            Workspace::query()->whereKey($id)->delete();
        },
        fn () => meterUsageDay(),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces');
    meterUsageDay();
    expect(ProjectUsageDay::query()->count())->toBe(0)->and(MeteredDay::query()->count())->toBe(1);
});

test('metering does not wait for a deployment that holds the workspace', function (): void {
    whileTransactionRunsWithoutBlockingUsage(
        fn () => Workspace::query()->whereKey($this->workspace->id)->lock(RowLock::NO_KEY_UPDATE)->firstOrFail(),
        fn () => meterUsageDay(),
    );

    expect(ProjectUsageDay::query()->count())->toBe(1);
});

/** `$run` on a second session must finish while the first holds `$hold`'s locks. */
function whileTransactionRunsWithoutBlockingUsage(Closure $hold, Closure $run): void
{
    config(['database.connections.pgsql_secondary' => config('database.connections.'.DB::getDefaultConnection())]);
    DB::purge('pgsql_secondary');
    $default = DB::getDefaultConnection();
    DB::beginTransaction();

    try {
        $hold();
        DB::connection('pgsql_secondary')->statement('SET lock_timeout = 250');
        DB::setDefaultConnection('pgsql_secondary');
        $run();
    } finally {
        DB::setDefaultConnection($default);
        DB::rollBack();
        DB::purge('pgsql_secondary');
    }
}

test('two snapshots of one hour are serialised, and only the first samples', function (): void {
    databaseIn($this->workspace, $this->node, ['size_bytes' => 9, 'size_checked_at' => now()]);
    $snapshot = app(SnapshotStorageUsageAction::class);

    $blocked = whileTransactionHoldsLocks(fn () => $snapshot->handle(), fn () => $snapshot->handle());

    expect($blocked->getMessage())->toContain('insert into "usage_storage_snapshots"')
        ->and($snapshot->handle())->toBeFalse()
        ->and(WorkspaceStorageSample::query()->sole()->bytes)->toBe(9);
});

test('the source migration completes after an interrupted run, in both directions', function (): void {
    $migration = require base_path('database/migrations/2026_12_23_000002_add_metering_sources.php');
    $index = 'agent_commands_run_job_claimed_at_index';
    $valid = static fn (): ?bool => DB::scalar('SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass(?)', [$index]);

    DB::statement("UPDATE pg_index SET indisvalid = false WHERE indexrelid = '{$index}'::regclass");
    DB::statement('ALTER TABLE deployments DROP COLUMN build_finished_at');
    $migration->up();
    expect($valid())->toBeTrue()->and(DB::getSchemaBuilder()->hasColumns('deployments', ['build_started_at', 'build_finished_at']))->toBeTrue();

    $migration->up();
    DB::statement('ALTER TABLE deployments DROP COLUMN build_started_at');
    $migration->down();
    $migration->down();
    expect($valid())->toBeNull()->and(DB::getSchemaBuilder()->hasColumn('deployments', 'build_finished_at'))->toBeFalse();
    $migration->up();
});
