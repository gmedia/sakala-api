<?php

declare(strict_types=1);

use App\Actions\Database\DeleteDatabaseAction;
use App\Actions\Database\RequestDatabaseExportAction;
use App\Enums\DatabaseExportStatus;
use App\Exceptions\Database\DatabaseExportInProgressException;
use App\Exceptions\Database\DatabaseExportStorageFullException;
use App\Models\DatabaseExport;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    enableDatabaseExports();
    Notification::fake();
    $this->node = exportNode();
    $this->team = databaseTeam();
    $this->database = databaseIn($this->team['workspace'], $this->node);
    $this->action = app(RequestDatabaseExportAction::class);
});

test('two owners cannot both start an export in one workspace, also of different databases', function (): void {
    $other = databaseIn($this->team['workspace'], $this->node);

    whileTransactionHoldsLocks(
        holdLocks: fn () => $this->action->handle($this->team['owner'], $this->team['workspace'], $this->database),
        contend: fn () => $this->action->handle($this->team['owner'], $this->team['workspace'], $other),
    );

    expect(fn () => $this->action->handle($this->team['owner'], $this->team['workspace'], $other))->toThrow(DatabaseExportInProgressException::class);
});

test('the database itself refuses a second open export of a workspace', function (): void {
    DatabaseExport::factory()->of($this->database)->queued()->create();

    expect(fn () => DatabaseExport::factory()->of(databaseIn($this->team['workspace'], $this->node))->queued()->create(['status' => DatabaseExportStatus::Running]))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('two workspaces cannot both take the last space of the bucket', function (): void {
    foreach (range(1, 2) as $_) {
        DatabaseExport::factory()->of(databaseIn(databaseTeam()['workspace'], $this->node))->queued()->create();
    }
    $elsewhere = databaseTeam();
    $other = databaseIn($elsewhere['workspace'], $this->node);

    $blocked = whileTransactionHoldsLocks(
        holdLocks: fn () => $this->action->handle($this->team['owner'], $this->team['workspace'], $this->database),
        contend: fn () => $this->action->handle($elsewhere['owner'], $elsewhere['workspace'], $other),
    );

    expect($blocked->getMessage())->toContain('pg_advisory_xact_lock')
        ->and(fn () => $this->action->handle($elsewhere['owner'], $elsewhere['workspace'], $other))->toThrow(DatabaseExportStorageFullException::class);
});

test('suspending locks the workspace before the project, as asking for an export and deploying do', function (): void {
    $project = Project::factory()->inWorkspace($this->team['workspace'])->create();
    $admin = User::factory()->create();

    $blocked = whileTransactionHoldsLocks(
        holdLocks: fn () => $this->action->handle($this->team['owner'], $this->team['workspace'], $this->database),
        contend: fn () => suspendedProject($admin, $project),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces');
});

test('deleting the database waits on the command a report holds, before it holds the database', function (): void {
    $export = $this->action->handle($this->team['owner'], $this->team['workspace'], $this->database);

    $blocked = whileTransactionHoldsLocks(
        holdLocks: fn () => DB::table('agent_commands')->where('id', $export->agent_command_id)->lockForUpdate()->get(),
        contend: fn () => app(DeleteDatabaseAction::class)->handle($this->team['owner'], $this->database),
    );

    expect(lockTimeoutTable($blocked))->toBe('agent_commands');
});
