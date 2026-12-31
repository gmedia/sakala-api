<?php

declare(strict_types=1);

use App\Data\Deployment\WaitingPushClaimData;
use App\Data\GitHub\PushData;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\PushDeployStatus;
use App\Enums\WaitingPushReason;
use App\Exceptions\Deployment\WaitingPushGoneException;
use App\Models\Deployment;
use App\Models\LimitProfile;
use App\Models\Project;
use App\Models\User;
use App\Models\WaitingPush;
use App\Services\Deployment\WaitingPushes;
use App\Services\GitHub\PushDeployer;
use App\Services\Runtime\ContainerSlotLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');

    $github = QueueGithub::fake();
    $github->branch = [queueSha(1), queueSha(2), queueSha(3)];
    $this->owner = User::factory()->create();
    $this->team = teamWorkspace($this->owner, [], ['limit_profile_id' => LimitProfile::factory()->create([
        'max_active_deployments' => 1,
        'max_active_containers' => 10,
        'max_projects' => 10,
    ])->id]);
});

function pushOf(int $commit): PushData
{
    return new PushData((string) Str::uuid(), 'main', queueSha($commit), "feat: {$commit}", 'hasan');
}

function waitingPushOf(Project $project, int $commit): WaitingPush
{
    app(WaitingPushes::class)->keep($project, pushOf($commit), WaitingPushReason::ActiveDeploymentLimit, null);

    return WaitingPush::query()->where('project_id', $project->id)->sole();
}

function startWaiting(Project $project, WaitingPush $waiting): PushDeployStatus
{
    return app(PushDeployer::class)->attempt($project, $waiting->toPushData(), new WaitingPushClaimData($waiting, null))->status;
}

test('a push that is starting cannot be cancelled any more', function (): void {
    Queue::fake();
    $project = queueProject($this->team, $this->owner);
    $waiting = waitingPushOf($project, 2);

    $blocked = whileTransactionHoldsLocks(
        holdLocks: fn () => startWaiting($project, $waiting),
        contend: fn () => app(WaitingPushes::class)->cancel($project, $waiting->delivery_id, $this->owner),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(fn () => app(WaitingPushes::class)->cancel($project, $waiting->delivery_id, $this->owner))->toThrow(WaitingPushGoneException::class)
        ->and(Deployment::query()->sole()->commit_sha)->toBe(queueSha(2));
});

test('a push that is being cancelled does not start', function (): void {
    Queue::fake();
    $project = queueProject($this->team, $this->owner);
    $waiting = waitingPushOf($project, 2);

    whileTransactionHoldsLocks(
        holdLocks: fn () => app(WaitingPushes::class)->cancel($project, $waiting->delivery_id, $this->owner),
        contend: fn () => startWaiting($project, $waiting),
    );

    expect(startWaiting($project, $waiting))->toBe(PushDeployStatus::Changed)
        ->and(Deployment::query()->count())->toBe(0);
});

test('letting go of a push takes the workspace first, like everything that creates a deployment', function (): void {
    Queue::fake();
    $project = queueProject($this->team, $this->owner);
    waitingPushOf($project, 2);

    // A webhook goes on to other projects of the workspace afterwards, so the
    // project row first would deadlock with a deployment being created.
    $blocked = whileTransactionHoldsLocks(
        holdLocks: fn () => app(ContainerSlotLock::class)->lock($project->workspace_id),
        contend: fn () => app(WaitingPushes::class)->dropOlderThan($project, pushOf(3)),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(WaitingPush::query()->count())->toBe(1);
});

test('two workers start one push once', function (): void {
    Queue::fake();
    $project = queueProject($this->team, $this->owner);
    $waiting = waitingPushOf($project, 2);

    $blocked = whileTransactionHoldsLocks(
        holdLocks: fn () => startWaiting($project, $waiting),
        contend: fn () => startWaiting($project, $waiting),
    );

    // The second finds the deployment of the first by its idempotency key.
    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(startWaiting($project, $waiting))->toBe(PushDeployStatus::Started)
        ->and(Deployment::query()->count())->toBe(1);
});

test('two workers never fill one free slot twice', function (): void {
    Queue::fake();
    $first = queueProject($this->team, $this->owner);
    $second = queueProject($this->team, $this->owner);
    $firstPush = waitingPushOf($first, 2);
    $secondPush = waitingPushOf($second, 2);

    $blocked = whileTransactionHoldsLocks(
        holdLocks: fn () => startWaiting($first, $firstPush),
        contend: fn () => startWaiting($second, $secondPush),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(startWaiting($second, $secondPush))->toBe(PushDeployStatus::Waiting)
        ->and(Deployment::query()->sole()->project_id)->toBe($first->id)
        ->and(WaitingPush::query()->sole()->project_id)->toBe($second->id);
});

test('two pushes of one project arriving together leave one that waits', function (): void {
    Queue::fake();
    $project = queueProject($this->team, $this->owner);

    whileTransactionHoldsLocks(
        holdLocks: fn () => waitingPushOf($project, 2),
        contend: fn () => waitingPushOf($project, 3),
    );
    waitingPushOf($project, 3);

    expect(WaitingPush::query()->sole()->commit_sha)->toBe(queueSha(3));
    // The database holds the rule whatever the code does.
    expect(fn () => WaitingPush::query()->sole()->replicate()->save())->toThrow(UniqueConstraintViolationException::class);
});

test('a push that arrives while the last deployment is ending still starts', function (): void {
    $busy = queueProject($this->team, $this->owner, ['branch' => 'lain']);
    $project = queueProject($this->team, $this->owner);
    $running = runningDeployment($busy, queueSha(1));
    $default = DB::getDefaultConnection();
    config(['database.connections.pgsql_secondary' => config("database.connections.{$default}")]);
    DB::purge('pgsql_secondary');

    DB::beginTransaction();
    endDeployment($running);

    // Another session: the slot still looks taken, so the push waits and finds no room.
    DB::setDefaultConnection('pgsql_secondary');
    DB::statement('SET lock_timeout = 2000');
    queuePush($this, queueSha(2))->assertOk();
    expect(WaitingPush::query()->count())->toBe(1);
    DB::setDefaultConnection($default);

    DB::commit();

    expect($project->deployments()->where('trigger', DeploymentTrigger::Webhook)->sole()->commit_sha)->toBe(queueSha(2))
        ->and($running->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and(WaitingPush::query()->count())->toBe(0);
});
