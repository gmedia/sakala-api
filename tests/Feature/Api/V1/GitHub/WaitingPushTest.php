<?php

declare(strict_types=1);

use App\Actions\Agent\ExpireAgentCommandsAction;
use App\Actions\Deployment\CreateDeploymentAction;
use App\Actions\Project\DeleteProjectAction;
use App\Data\Deployment\CreateDeploymentData;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\GithubInstallationStatus;
use App\Enums\ProjectStatus;
use App\Enums\WaitingPushReason;
use App\Enums\WorkspaceRole;
use App\Jobs\Deployment\StartWaitingPushesJob;
use App\Models\AgentCommand;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\LimitProfile;
use App\Models\Project;
use App\Models\User;
use App\Models\WaitingPush;
use App\Models\Workspace;
use App\Services\Deployment\WaitingPushes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->github = QueueGithub::fake();
    $this->github->branch = [queueSha(1), queueSha(2), queueSha(3), queueSha(4)];
    $this->owner = User::factory()->create();
    $this->team = teamWorkspace($this->owner);
});

/** @return array{Project, Deployment} A project whose only slot is taken by a deployment of commit 1. */
function busyProject(Workspace $team, User $owner, array $attributes = []): array
{
    $project = queueProject($team, $owner, $attributes);

    return [$project, runningDeployment($project, queueSha(1))];
}

function giveTeamDeployments(Workspace $team, int $deployments, ?int $buildsPerHour = null): void
{
    $team->update(['limit_profile_id' => LimitProfile::factory()->create([
        'max_active_deployments' => $deployments,
        'max_active_containers' => 10,
        'max_projects' => 10,
        'max_builds_per_hour' => $buildsPerHour,
    ])->id]);
}

/** The newest deployment a push made, if any. */
function pushedDeployment(Project $project): ?Deployment
{
    return $project->deployments()->where('trigger', DeploymentTrigger::Webhook)->latest('sequence')->first();
}

function auditsOf(Project $project, string $action): array
{
    return AuditEvent::query()->where('subject_id', $project->id)->where('action', $action)->orderBy('id')->get()->pluck('metadata')->all();
}

/** Mails that left through the `array` transport. */
function sentMails(): int
{
    return count(app('mailer')->getSymfonyTransport()->messages());
}

test('a push over the deployment limit waits, and tells no one', function (): void {
    [$project] = busyProject($this->team, $this->owner);
    $delivery = (string) Str::uuid();

    queuePush($this, queueSha(2), delivery: $delivery)->assertOk();
    queuePush($this, queueSha(2), delivery: $delivery)->assertOk()->assertJsonPath('duplicate', true);

    $waiting = WaitingPush::query()->sole();

    expect($waiting->project_id)->toBe($project->id)
        ->and($waiting->commit_sha)->toBe(queueSha(2))
        ->and($waiting->pusher_name)->toBe('hasan')
        ->and($waiting->waiting_for)->toBe(WaitingPushReason::ActiveDeploymentLimit)
        ->and(pushedDeployment($project))->toBeNull()
        ->and(auditsOf($project, 'project.auto_deploy_skipped'))->toBe([])
        ->and(auditsOf($project, 'project.push_waiting'))->toHaveCount(1)
        ->and($this->owner->notifications()->count())->toBe(0);
    expect(sentMails())->toBe(0);
});

test('the waiting push deploys once the running deployment ends, however it ended', function (DeploymentStatus $end): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));

    endDeployment($running, $end);

    $deployment = pushedDeployment($project);

    expect($deployment?->commit_sha)->toBe(queueSha(2))
        ->and($deployment->triggered_by_name)->toBe('hasan')
        ->and($deployment->requested_by)->toBe($this->owner->id)
        ->and(WaitingPush::query()->count())->toBe(0)
        ->and(auditsOf($project, 'project.waiting_push_started')[0]['deployment_id'])->toBe($deployment->id);
})->with([DeploymentStatus::Succeeded, DeploymentStatus::Failed, DeploymentStatus::Cancelled]);

test('when the event is lost, the scheduler starts the push', function (): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));

    // The deployment ends without anything running for it: the job was lost.
    Deployment::query()->whereKey($running->id)->update(['status' => DeploymentStatus::Failed]);
    expect(pushedDeployment($project))->toBeNull();

    $this->artisan('deployments:start-waiting-pushes')->assertSuccessful();

    expect(pushedDeployment($project)?->commit_sha)->toBe(queueSha(2));
});

test('a queue that cannot be reached does not fail the end of a deployment', function (): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('queue is down'));

    endDeployment($running);

    expect($running->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and(WaitingPush::query()->count())->toBe(1);
});

test('a newer push takes the place of the older one and keeps the place in the queue', function (): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));
    $since = WaitingPush::query()->sole()->waiting_since;

    $this->travel(10)->minutes();
    queuePush($this, queueSha(3));

    $waiting = WaitingPush::query()->sole();

    expect($waiting->commit_sha)->toBe(queueSha(3))
        ->and($waiting->waiting_since->equalTo($since))->toBeTrue()
        ->and($waiting->received_at->greaterThan($since))->toBeTrue()
        ->and(auditsOf($project, 'project.push_waiting')[1]['replaced_commit_sha'])->toBe(queueSha(2));

    endDeployment($running);

    expect($project->deployments()->where('trigger', DeploymentTrigger::Webhook)->pluck('commit_sha')->all())->toBe([queueSha(3)]);
});

test('an older push delivered late does not take the place of a newer one', function (int $newerAt, int $olderAt): void {
    [$project] = busyProject($this->team, $this->owner);

    queuePush($this, queueSha(3), ['before' => queueSha(2), 'repository' => ['pushed_at' => $newerAt]]);
    queuePush($this, queueSha(2), ['before' => queueSha(1), 'repository' => ['pushed_at' => $olderAt]]);

    expect(WaitingPush::query()->sole()->commit_sha)->toBe(queueSha(3))
        ->and(auditsOf($project, 'project.waiting_push_dropped')[0])->toMatchArray(['commit_sha' => queueSha(2), 'reason' => 'superseded_by_push']);
})->with([
    'by the time GitHub received them' => [1_798_000_060, 1_798_000_000],
    'within one second, by before and after' => [1_798_000_000, 1_798_000_000],
]);

test('a force push back to an earlier commit is newer', function (): void {
    busyProject($this->team, $this->owner);

    queuePush($this, queueSha(3), ['before' => queueSha(2), 'repository' => ['pushed_at' => 1_798_000_000]]);
    queuePush($this, queueSha(2), ['before' => queueSha(3), 'repository' => ['pushed_at' => 1_798_000_000]]);

    expect(WaitingPush::query()->sole()->commit_sha)->toBe(queueSha(2));
});

test('one free slot takes one push, the longest waiting project first', function (): void {
    [$busy, $running] = busyProject($this->team, $this->owner);
    $first = queueProject($this->team, $this->owner);
    $second = queueProject($this->team, $this->owner);
    giveTeamDeployments($this->team, 1);
    // One project on another branch each time, so each push reaches one project.
    $busy->update(['branch' => 'lain']);
    $second->update(['auto_deploy' => false]);
    queuePush($this, queueSha(2));
    $this->travel(1)->minutes();
    $second->update(['auto_deploy' => true]);
    queuePush($this, queueSha(3));
    // The first project waits longer although its push was replaced just now.
    expect(WaitingPush::query()->orderBy('waiting_since')->pluck('project_id')->all())->toBe([$first->id, $second->id]);

    endDeployment($running);

    expect(pushedDeployment($first))->not->toBeNull()
        ->and(pushedDeployment($second))->toBeNull();

    endDeployment(pushedDeployment($first));

    expect(pushedDeployment($second)?->commit_sha)->toBe(queueSha(3))
        ->and(WaitingPush::query()->count())->toBe(0);
});

test('a project busy with its own deployment does not hold up the others', function (): void {
    giveTeamDeployments($this->team, 2);
    [$first] = busyProject($this->team, $this->owner);
    [$other, $otherRunning] = busyProject($this->team, $this->owner);
    $second = queueProject($this->team, $this->owner, ['auto_deploy' => false]);
    $other->update(['branch' => 'lain']);
    queuePush($this, queueSha(2));
    $this->travel(1)->minutes();
    $second->update(['auto_deploy' => true]);
    queuePush($this, queueSha(3));

    endDeployment($otherRunning);

    expect(pushedDeployment($first))->toBeNull()
        ->and(pushedDeployment($second)?->commit_sha)->toBe(queueSha(3));
});

test('a push over the build rate limit waits for the slot instead of being skipped', function (): void {
    giveTeamDeployments($this->team, 1, buildsPerHour: 1);
    $project = queueProject($this->team, $this->owner);
    runningDeployment($project, queueSha(1), ['status' => DeploymentStatus::Succeeded, 'created_at' => now()->subMinutes(48)]);

    queuePush($this, queueSha(2))->assertOk();

    expect(WaitingPush::query()->sole()->waiting_for)->toBe(WaitingPushReason::BuildRateLimit)
        ->and($this->owner->notifications()->count())->toBe(0);

    $this->travel(11)->minutes();
    $this->artisan('deployments:start-waiting-pushes');
    expect(pushedDeployment($project))->toBeNull();

    $this->travel(2)->minutes();
    $this->artisan('deployments:start-waiting-pushes');
    expect(pushedDeployment($project)?->commit_sha)->toBe(queueSha(2));
});

test('a rollback while a push waits holds it with the pushes of the pause', function (): void {
    giveTeamDeployments($this->team, 1);
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));
    $running->update(['status' => DeploymentStatus::Succeeded]);
    $rollback = Deployment::factory()->for($project)->make(['status' => DeploymentStatus::Queued, 'sequence' => 9, 'trigger' => DeploymentTrigger::Rollback, 'branch' => 'main', 'commit_sha' => queueSha(1)]);
    $rollback->save();
    $project->update(['auto_deploy' => false, 'auto_deploy_paused_at' => now(), 'auto_deploy_paused_by_deployment_id' => $rollback->id]);

    app(WaitingPushes::class)->settleAfterDeployment($project, $rollback);

    expect(WaitingPush::query()->count())->toBe(0)
        ->and(auditsOf($project, 'project.push_skipped')[0])->toMatchArray(['reason' => 'auto_deploy_paused', 'commit_sha' => queueSha(2)]);

    $this->actingAs($this->owner, 'web');
    $this->getJson("/api/v1/app/projects/{$project->id}")->assertOk()
        ->assertJsonPath('data.auto_deploy_pause.held_push_count', 1)
        ->assertJsonPath('data.waiting_push', null);
});

test('deploying a chosen commit makes the waiting push obsolete', function (): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));
    $running->update(['status' => DeploymentStatus::Succeeded]);

    app(CreateDeploymentAction::class)->handle($project, $this->owner, new CreateDeploymentData(branch: 'main', requestedCommit: queueSha(1)));

    expect(WaitingPush::query()->count())->toBe(0)
        ->and(auditsOf($project, 'project.waiting_push_dropped')[0]['reason'])->toBe('commit_chosen');
});

test('a deployment that already contains the pushed commit makes it obsolete', function (int $deployed): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));
    // Someone deployed the head by hand meanwhile, and it ended before anything looked.
    $running->update(['status' => DeploymentStatus::Succeeded]);
    runningDeployment($project, queueSha($deployed), ['status' => DeploymentStatus::Failed]);

    $this->artisan('deployments:start-waiting-pushes');

    expect(pushedDeployment($project))->toBeNull()
        ->and(WaitingPush::query()->count())->toBe(0)
        ->and(auditsOf($project, 'project.waiting_push_dropped')[0]['reason'])->toBe('already_deployed')
        ->and($this->owner->notifications()->count())->toBe(0);
})->with(['the same commit' => 2, 'a newer commit' => 3]);

test('an older push delivered after the newer one deployed never deploys over it', function (): void {
    $project = queueProject($this->team, $this->owner);
    $running = runningDeployment($project, queueSha(3));
    queuePush($this, queueSha(2));

    endDeployment($running);

    expect(pushedDeployment($project))->toBeNull()
        ->and(WaitingPush::query()->count())->toBe(0);
});

test('a manual deployment that read the branch before the push does not make it obsolete', function (): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(3));
    $running->update(['status' => DeploymentStatus::Succeeded]);
    $manual = runningDeployment($project, queueSha(2));

    endDeployment($manual);

    expect(pushedDeployment($project)?->commit_sha)->toBe(queueSha(3));
});

test('a push after a force push deploys although the last deployment is not in its history', function (): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    $this->github->branch = [queueSha(8), queueSha(9)];
    queuePush($this, queueSha(9));

    endDeployment($running);

    expect(pushedDeployment($project)?->commit_sha)->toBe(queueSha(9));
});

test('a force push back to an earlier commit deploys over the commit it took back', function (): void {
    $project = queueProject($this->team, $this->owner);
    $running = runningDeployment($project, queueSha(3));
    // GitHub still answers for the commit that is no longer on the branch.
    $this->github->branch = [queueSha(1), queueSha(2)];
    $this->github->known = [queueSha(1), queueSha(2), queueSha(3)];
    queuePush($this, queueSha(2), ['before' => queueSha(3), 'forced' => true]);

    endDeployment($running);

    expect(pushedDeployment($project)?->commit_sha)->toBe(queueSha(2));
});

test('a waiting push that people must hear about is reported once like any skipped push', function (Closure $change, string $reason, string $says): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));
    $change($this, $project);
    $running->update(['status' => DeploymentStatus::Succeeded]);

    $this->artisan('deployments:start-waiting-pushes');
    $this->artisan('deployments:start-waiting-pushes');

    expect(pushedDeployment($project))->toBeNull()
        ->and(WaitingPush::query()->count())->toBe(0)
        ->and(auditsOf($project, 'project.auto_deploy_skipped'))->toBe([['reason' => $reason, 'commit_sha' => queueSha(2)]])
        ->and($this->owner->notifications()->sole()->data['message'])->toContain($says);
    expect(sentMails())->toBe(1);
})->with([
    'commit forced off the branch' => [fn (object $test) => $test->github->branch = [queueSha(1), queueSha(7)], 'commit_not_on_branch', 'sudah tidak ada di branch main'],
    'branch deleted' => [fn (object $test) => $test->github->branchDeleted = true, 'commit_not_on_branch', 'sudah tidak ada di branch main'],
    'suspended' => [fn (object $test, Project $project) => $project->update(['status' => ProjectStatus::Suspended]), 'project_suspended', 'sedang ditangguhkan'],
    'moved' => [fn (object $test, Project $project) => $project->update(['workspace_id' => teamWorkspace($test->owner)->id]), 'project_moved', 'dipindahkan ke workspace lain'],
    'installation removed' => [fn () => queueInstallation()->update(['status' => GithubInstallationStatus::Removed]), 'repository_access_revoked', 'tidak lagi punya akses'],
    'waited a day' => [fn (object $test) => $test->travel(WaitingPush::MAX_WAIT_HOURS * 60 + 1)->minutes(), 'waiting_push_expired', 'menunggu giliran selama 24 jam'],
]);

test('a waiting push nobody wants any more goes quietly', function (Closure $change, string $reason): void {
    [$project] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));
    $change($this, $project);

    // Settled although there is still no room.
    $this->artisan('deployments:start-waiting-pushes');

    expect(WaitingPush::query()->count())->toBe(0)
        ->and(auditsOf($project, 'project.waiting_push_dropped')[0]['reason'])->toBe($reason)
        ->and($this->owner->notifications()->count())->toBe(0);
})->with([
    'auto-deploy off' => [fn (object $test, Project $project) => $project->update(['auto_deploy' => false]), 'auto_deploy_off'],
    'another branch' => [fn (object $test, Project $project) => $project->update(['branch' => 'develop']), 'branch_changed'],
    'deleted' => [fn (object $test, Project $project) => app(DeleteProjectAction::class)->handle($project, $test->owner), 'project_deleted'],
]);

test('while GitHub does not answer the push keeps waiting and nothing is guessed', function (): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));
    $this->github->outage = 500;

    endDeployment($running);

    expect(pushedDeployment($project))->toBeNull()
        ->and(WaitingPush::query()->sole()->not_before?->isFuture())->toBeTrue();

    $this->github->outage = null;
    $this->artisan('deployments:start-waiting-pushes');
    expect(pushedDeployment($project))->toBeNull();

    $this->travel(3)->minutes();
    $this->artisan('deployments:start-waiting-pushes');
    expect(pushedDeployment($project)?->commit_sha)->toBe(queueSha(2));
});

test('without room nothing asks GitHub', function (): void {
    busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));

    $this->artisan('deployments:start-waiting-pushes');

    expect($this->github->asked)->toBe([])
        ->and(WaitingPush::query()->count())->toBe(1);
});

test('what changes while GitHub is asked is seen under the lock', function (Closure $meanwhile, ?int $waitsAfter): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));
    $this->github->meanwhile = fn () => $meanwhile($this, $project->fresh());

    endDeployment($running);

    expect($project->deployments()->where('commit_sha', queueSha(2))->count())->toBe(0)
        ->and(WaitingPush::query()->value('commit_sha'))->toBe($waitsAfter === null ? null : queueSha($waitsAfter));
})->with([
    'cancelled' => [function (object $test, Project $project): void {
        $test->actingAs($test->owner, 'web');
        $test->deleteJson("/api/v1/app/projects/{$project->id}/waiting-pushes/".WaitingPush::query()->value('delivery_id'))->assertNoContent();
    }, null],
    'replaced by a newer push' => [fn (object $test, Project $project) => WaitingPush::query()->update(['commit_sha' => queueSha(3), 'delivery_id' => (string) Str::uuid()]), 3],
    'auto-deploy turned off' => [fn (object $test, Project $project) => $project->update(['auto_deploy' => false]), 2],
    'another deployment came and went' => [fn (object $test, Project $project) => runningDeployment($project, queueSha(4), ['status' => DeploymentStatus::Failed]), 2],
]);

test('a newer push that finds room removes the older one that waits', function (): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));
    Deployment::query()->whereKey($running->id)->update(['status' => DeploymentStatus::Succeeded]);

    queuePush($this, queueSha(3));

    expect(pushedDeployment($project)?->commit_sha)->toBe(queueSha(3))
        ->and(WaitingPush::query()->count())->toBe(0);
});

test('in a monorepo a push for another folder still counts for a project whose push waits or was cancelled', function (bool $cancelled): void {
    [$project, $running] = busyProject($this->team, $this->owner, ['root_directory' => 'apps/web']);
    queueProject($this->team, $this->owner, ['root_directory' => 'apps/api', 'auto_deploy' => false]);
    $running->update(['status' => DeploymentStatus::Succeeded]);
    $running = runningDeployment($project, queueSha(1));
    $commits = fn (string $path): array => ['created' => false, 'forced' => false, 'commits' => [['added' => [], 'removed' => [], 'modified' => [$path]]]];
    queuePush($this, queueSha(2), $commits('apps/web/a.ts'));

    if ($cancelled) {
        $this->actingAs($this->owner, 'web');
        $this->deleteJson("/api/v1/app/projects/{$project->id}/waiting-pushes/".WaitingPush::query()->value('delivery_id'))->assertNoContent();
    }

    queuePush($this, queueSha(3), $commits('apps/api/b.ts'));

    expect(WaitingPush::query()->sole()->commit_sha)->toBe(queueSha(3));
})->with(['waits' => false, 'cancelled' => true]);

test('the project shows the push that waits', function (): void {
    [$project] = busyProject($this->team, $this->owner);
    $this->actingAs($this->owner, 'web');
    $this->getJson("/api/v1/app/projects/{$project->id}")->assertOk()->assertJsonPath('data.waiting_push', null);

    queuePush($this, queueSha(2), delivery: 'f47ac10b-58cc-4372-a567-0e02b2c3d479');

    $this->getJson("/api/v1/app/projects/{$project->id}")->assertOk()->assertJsonPath('data.waiting_push', [
        'delivery_id' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479',
        'commit_sha' => queueSha(2),
        'commit_message' => 'feat: aaa2',
        'branch' => 'main',
        'pushed_by' => 'hasan',
        'waiting_for' => 'active_deployment_limit',
        'waiting_since' => now()->toAtomString(),
        'expires_at' => now()->addHours(24)->toAtomString(),
    ]);
});

test('owners and members cancel the push they see, viewers and strangers do not', function (): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    $member = User::factory()->create();
    $viewer = User::factory()->create();
    addWorkspaceMember($this->team, $member, WorkspaceRole::Member);
    addWorkspaceMember($this->team, $viewer, WorkspaceRole::Viewer);
    queuePush($this, queueSha(2));
    $seen = WaitingPush::query()->sole()->delivery_id;
    $url = "/api/v1/app/projects/{$project->id}/waiting-pushes/";

    foreach ([$viewer, User::factory()->create()] as $refused) {
        $this->actingAs($refused, 'web');
        $this->deleteJson($url.$seen)->assertForbidden();
    }

    queuePush($this, queueSha(3));
    $this->actingAs($member, 'web');
    $this->deleteJson($url.$seen)->assertConflict()->assertJsonPath('code', 'WAITING_PUSH_GONE');
    expect(WaitingPush::query()->count())->toBe(1);

    $this->deleteJson($url.WaitingPush::query()->sole()->delivery_id)->assertNoContent();
    endDeployment($running);

    $audit = AuditEvent::query()->where('action', 'project.waiting_push_cancelled')->sole();
    expect(pushedDeployment($project))->toBeNull()
        ->and($audit->actor_id)->toBe((string) $member->id)
        ->and($audit->metadata['commit_sha'])->toBe(queueSha(3))
        ->and($this->owner->notifications()->where('data->category', 'project_issue')->count())->toBe(0);
});

test('the sweep queues one job per workspace with a waiting push', function (): void {
    busyProject($this->team, $this->owner);
    queueProject($this->team, $this->owner);
    queuePush($this, queueSha(2));
    Queue::fake();

    $this->artisan('deployments:start-waiting-pushes');

    Queue::assertPushed(StartWaitingPushesJob::class, 1);
    expect(WaitingPush::query()->count())->toBe(2);
});

test('a deployment that got stuck and is closed by the sweep frees the slot', function (): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    AgentCommand::factory()->create([
        'type' => AgentCommandType::DeployProject,
        'status' => AgentCommandStatus::Running,
        'project_id' => $project->id,
        'deployment_id' => $running->id,
        'lease_expires_at' => now()->subMinute(),
    ]);
    queuePush($this, queueSha(2));

    app(ExpireAgentCommandsAction::class)->handle();

    expect($running->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and(pushedDeployment($project)?->commit_sha)->toBe(queueSha(2));
});

test('a push does not start as someone who still has to accept the documents', function (): void {
    [$project, $running] = busyProject($this->team, $this->owner);
    queuePush($this, queueSha(2));
    $this->owner->legalAcceptances()->delete();

    endDeployment($running);

    expect(pushedDeployment($project))->toBeNull()
        ->and(WaitingPush::query()->count())->toBe(0)
        ->and(auditsOf($project, 'project.auto_deploy_skipped')[0]['reason'])->toBe('legal_acceptance_required');
});

test('the account export has the push that waits', function (): void {
    $personal = $this->owner->personalWorkspace()->firstOrFail();
    $project = queueProject($personal, $this->owner);
    runningDeployment($project, queueSha(1));
    queuePush($this, queueSha(2));

    $this->actingAs($this->owner, 'web')->getJson('/api/v1/auth/account/export')
        ->assertOk()
        ->assertJsonPath('data.projects.0.waiting_push.commit_sha', queueSha(2));
});
