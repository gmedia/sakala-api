<?php

declare(strict_types=1);

use App\Actions\Assignment\RunAssignmentCheckAction;
use App\Actions\Deployment\TransitionDeploymentAction;
use App\Enums\AssignmentCheckTrigger;
use App\Enums\ClassroomStaffRole;
use App\Enums\DeploymentStatus;
use App\Enums\RuntimeStatus;
use App\Enums\WorkspaceRole;
use App\Jobs\Learn\RunAssignmentCheckJob;
use App\Models\AssignmentCheck;
use App\Models\AssignmentSubmission;
use App\Models\ClassroomEnrollment;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\User;
use App\Services\Learn\AssignmentRules;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

// The check that runs after a deployment succeeds, and "Periksa ulang"
// (ADR-026, decision 8). Every request goes to Http::fake().

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    learnHostedProjectDomain();
    Notification::fake();
    Http::preventStrayRequests();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);
    $this->assignment = learnAssignment($this->teacher, $this->classroom, ['check_path' => '/health']);

    $this->student = User::factory()->create();
    $this->seat = learnJoin($this->student, $this->token);
    $this->project = Project::factory()->inWorkspace($this->seat, $this->student)->create(['slug' => 'profil-ani']);
    $this->enrollment = ClassroomEnrollment::query()->where('user_id', $this->student->id)->sole();
    $this->actingAs($this->student, 'web')->putJson("/api/v1/app/assignments/{$this->assignment->id}/project", ['project_id' => $this->project->id])->assertOk();
    $this->submission = AssignmentSubmission::query()->sole();
});

const CHECK_URL = 'https://profil-ani.sakala.app/health';

/** A deployment of the project that the agent reports as succeeded, through the real transition. */
function succeedDeployment(Project $project, int $sequence): Deployment
{
    $deployment = Deployment::factory()->create([
        'project_id' => $project->id,
        'sequence' => $sequence,
        'status' => DeploymentStatus::HealthChecking,
        'commit_sha' => sha1((string) $sequence),
    ]);

    return app(TransitionDeploymentAction::class)->handle($deployment, DeploymentStatus::Succeeded);
}

test('a successful deployment of a linked project is checked once with a GET to its platform URL plus the path', function (): void {
    Http::fake([CHECK_URL => Http::response('ok', 200)]);

    $deployment = succeedDeployment($this->project, 1);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === CHECK_URL
        && $request->method() === 'GET'
        && $request->header('User-Agent') === ['Sakala-Learn-Check/1']);

    $check = AssignmentCheck::query()->sole();
    expect($check->submission_id)->toBe($this->submission->id)
        ->and($check->deployment_id)->toBe($deployment->id)
        ->and($check->trigger)->toBe(AssignmentCheckTrigger::Deploy)
        ->and($check->result->value)->toBe('passed')
        ->and($check->http_status)->toBe(200)
        ->and($check->duration_ms)->toBeGreaterThanOrEqual(0);
});

test('the check job is queued after commit, only for linked projects, and only while Learn is on', function (): void {
    Queue::fake([RunAssignmentCheckJob::class]);

    succeedDeployment($this->project, 1);
    Queue::assertPushed(RunAssignmentCheckJob::class, fn (RunAssignmentCheckJob $job): bool => $job->submissionId === $this->submission->id && $job->trigger === AssignmentCheckTrigger::Deploy);
    expect(new RunAssignmentCheckJob('a', 'b', AssignmentCheckTrigger::Deploy))->toBeInstanceOf(ShouldQueueAfterCommit::class);

    Queue::fake([RunAssignmentCheckJob::class]);
    $unlinked = Project::factory()->inWorkspace($this->seat, $this->student)->create();
    succeedDeployment($unlinked, 1);
    Queue::assertNothingPushed();

    config(['sakala.learn.enabled' => false]);
    succeedDeployment($this->project, 2);
    Queue::assertNothingPushed();
});

test('a job that runs after Learn was turned off stays silent', function (): void {
    $deployment = learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    config(['sakala.learn.enabled' => false]);

    (new RunAssignmentCheckJob($this->submission->id, $deployment->id, AssignmentCheckTrigger::Deploy))->handle(app(RunAssignmentCheckAction::class));

    Http::assertNothingSent();
    expect(AssignmentCheck::query()->count())->toBe(0);
});

test('a redirect is not followed: the 3xx is the result', function (): void {
    Http::fake([
        CHECK_URL => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
        '*' => Http::response('metadata', 200),
    ]);

    succeedDeployment($this->project, 1);

    Http::assertSentCount(1);
    expect(AssignmentCheck::query()->sole())
        ->result->value->toBe('failed')
        ->http_status->toBe(302);
});

test('a non-2xx answer fails with its status, and no answer is unreachable', function (): void {
    Http::fakeSequence(CHECK_URL)
        ->push('boom', 500)
        ->pushFailedConnection();

    succeedDeployment($this->project, 1);
    succeedDeployment($this->project, 2);

    $checks = AssignmentCheck::query()->orderBy('id')->get();
    expect($checks->pluck('result')->map->value->all())->toBe(['failed', 'unreachable'])
        ->and($checks->pluck('http_status')->all())->toBe([500, null]);
});

test('a timeout is unreachable', function (): void {
    Http::fake([CHECK_URL => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 10001 milliseconds')]);

    succeedDeployment($this->project, 1);

    expect(AssignmentCheck::query()->sole())->result->value->toBe('unreachable')->http_status->toBeNull();
});

test('the response body is never read, and the stream is closed', function (): void {
    $read = false;
    $closed = false;
    $body = FnStream::decorate(Utils::streamFor(str_repeat('x', 1024)), [
        'read' => function () use (&$read): string {
            $read = true;

            return '';
        },
        'getContents' => function () use (&$read): string {
            $read = true;

            return '';
        },
        '__toString' => function () use (&$read): string {
            $read = true;

            return '';
        },
        'close' => function () use (&$closed): void {
            $closed = true;
        },
    ]);
    Http::fake([CHECK_URL => fn () => Create::promiseFor(new PsrResponse(200, [], $body))]);

    succeedDeployment($this->project, 1);

    expect($read)->toBeFalse()
        ->and($closed)->toBeTrue()
        ->and(AssignmentCheck::query()->sole()->result->value)->toBe('passed');
});

test('only the newest 20 checks of a submission are kept', function (): void {
    Http::fake([CHECK_URL => Http::response('ok', 200)]);

    foreach (range(1, 23) as $sequence) {
        succeedDeployment($this->project, $sequence);
    }

    $kept = AssignmentCheck::query()->orderBy('id')->get();
    expect($kept)->toHaveCount(20)
        ->and(Deployment::query()->whereKey($kept->first()->deployment_id)->value('sequence'))->toBe(4);
});

test('a check never wakes a project or checks a deployment that no longer serves it', function (): void {
    $deployment = learnDeployment($this->project, DeploymentStatus::Succeeded, 2);
    $action = app(RunAssignmentCheckAction::class);

    $this->project->update(['runtime_status' => RuntimeStatus::Sleeping]);
    expect($action->handle($this->submission->id, $deployment->id, AssignmentCheckTrigger::Deploy))->toBeNull();

    $this->project->update(['runtime_status' => RuntimeStatus::Running]);
    $newer = learnDeployment($this->project, DeploymentStatus::Succeeded, 3);
    expect($action->handle($this->submission->id, $deployment->id, AssignmentCheckTrigger::Deploy))->toBeNull();

    // A late completion of an older attempt queues no check at all.
    Queue::fake([RunAssignmentCheckJob::class]);
    $older = Deployment::factory()->create(['project_id' => $this->project->id, 'sequence' => 1, 'status' => DeploymentStatus::Building]);
    app(TransitionDeploymentAction::class)->handle($older, DeploymentStatus::Succeeded);
    Queue::assertNothingPushed();

    Http::assertNothingSent();
    expect(AssignmentCheck::query()->count())->toBe(0)
        ->and($this->project->fresh()->active_deployment_id)->toBe($newer->id);
});

test('a stored path that is not safe is never requested', function (): void {
    $deployment = learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    $this->assignment->forceFill(['check_path' => '//169.254.169.254/'])->saveQuietly();

    expect(app(RunAssignmentCheckAction::class)->handle($this->submission->id, $deployment->id, AssignmentCheckTrigger::Deploy))->toBeNull();

    Http::assertNothingSent();
});

test('"Periksa ulang" checks running projects and skips the others without a request', function (): void {
    Http::fake(['*' => Http::response('ok', 200)]);
    learnDeployment($this->project, DeploymentStatus::Succeeded, 1);

    $sleepy = User::factory()->create();
    $sleepySeat = learnJoin($sleepy, $this->token);
    $sleepyProject = Project::factory()->inWorkspace($sleepySeat, $sleepy)->create();
    $this->actingAs($sleepy, 'web')->putJson("/api/v1/app/assignments/{$this->assignment->id}/project", ['project_id' => $sleepyProject->id])->assertOk();
    learnDeployment($sleepyProject, DeploymentStatus::Succeeded, 1);
    $sleepyProject->update(['runtime_status' => RuntimeStatus::Sleeping]);

    $failed = User::factory()->create();
    $failedSeat = learnJoin($failed, $this->token);
    $failedProject = Project::factory()->inWorkspace($failedSeat, $failed)->create(['runtime_status' => RuntimeStatus::Failed]);
    $this->actingAs($failed, 'web')->putJson("/api/v1/app/assignments/{$this->assignment->id}/project", ['project_id' => $failedProject->id])->assertOk();

    $idle = User::factory()->create();
    learnJoin($idle, $this->token);

    $response = $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/assignments/{$this->assignment->id}/checks")
        ->assertAccepted();

    expect($response->json('data'))->toBe([
        ['enrollment_id' => $this->enrollment->id, 'submission_id' => $this->submission->id, 'outcome' => 'queued', 'reason' => null],
        ['enrollment_id' => ClassroomEnrollment::query()->where('user_id', $sleepy->id)->value('id'), 'submission_id' => AssignmentSubmission::query()->where('project_id', $sleepyProject->id)->value('id'), 'outcome' => 'skipped', 'reason' => 'sleeping'],
        ['enrollment_id' => ClassroomEnrollment::query()->where('user_id', $failed->id)->value('id'), 'submission_id' => AssignmentSubmission::query()->where('project_id', $failedProject->id)->value('id'), 'outcome' => 'skipped', 'reason' => 'not_running'],
        ['enrollment_id' => ClassroomEnrollment::query()->where('user_id', $idle->id)->value('id'), 'submission_id' => null, 'outcome' => 'skipped', 'reason' => 'no_project'],
    ]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === CHECK_URL);
    expect(AssignmentCheck::query()->sole()->trigger)->toBe(AssignmentCheckTrigger::Manual);
});

test('"Periksa ulang" is limited per class round and per project, and a mentor may ask too', function (): void {
    Http::fake(['*' => Http::response('ok', 200)]);
    learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Viewer);
    addClassroomStaff($this->classroom, $mentor, ClassroomStaffRole::Mentor);
    $url = "/api/v1/app/assignments/{$this->assignment->id}/checks";

    $this->actingAs($mentor, 'web')->postJson($url, ['enrollment_id' => $this->enrollment->id])->assertAccepted()
        ->assertJsonPath('data.0.outcome', 'queued');
    $this->actingAs($this->teacher, 'web')->postJson($url, ['enrollment_id' => $this->enrollment->id])
        ->assertStatus(429)
        ->assertJsonPath('code', 'ASSIGNMENT_CHECK_RATE_LIMITED')
        ->assertJsonPath('retry_after', 60);

    $this->travel(61)->seconds();
    $this->actingAs($this->teacher, 'web')->postJson($url)->assertAccepted();
    $this->actingAs($this->teacher, 'web')->postJson($url)->assertStatus(429)->assertJsonPath('code', 'ASSIGNMENT_CHECK_RATE_LIMITED');

    // Another assignment of the same class shares the class round limit.
    $second = learnAssignment($this->teacher, $this->classroom, ['title' => 'Kedua']);
    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/assignments/{$second->id}/checks")->assertStatus(429);

    $this->travel(10)->minutes();
    $this->actingAs($this->teacher, 'web')->postJson($url)->assertAccepted();

    expect(AssignmentCheck::query()->count())->toBe(3);
});

test('"Periksa ulang" and check history take only participants of the class, and each side reads only what it may', function (): void {
    Http::fake(['*' => Http::response('nope', 503)]);
    learnDeployment($this->project, DeploymentStatus::Succeeded, 1);

    $otherTeacher = User::factory()->create();
    addWorkspaceMember($this->host, $otherTeacher, WorkspaceRole::Member);
    $classB = learnClassroom($otherTeacher, $this->host, ['name' => 'Kelas B']);
    $outsider = User::factory()->create();
    learnJoin($outsider, learnJoinToken($otherTeacher, $classB));
    $foreignEnrollment = ClassroomEnrollment::query()->where('user_id', $outsider->id)->value('id');

    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/assignments/{$this->assignment->id}/checks", ['enrollment_id' => $foreignEnrollment])
        ->assertNotFound()->assertJsonPath('message', 'Data tidak ditemukan.')->assertJsonMissingPath('code');
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/participants/{$foreignEnrollment}/checks")
        ->assertNotFound();

    $this->actingAs($this->teacher, 'web')->postJson("/api/v1/app/assignments/{$this->assignment->id}/checks", ['enrollment_id' => $this->enrollment->id])->assertAccepted();

    $staffView = $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/participants/{$this->enrollment->id}/checks")->assertOk();
    $ownView = $this->actingAs($this->student, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/submission/checks")->assertOk();

    expect($staffView->json('data'))->toBe($ownView->json('data'))
        ->and(array_keys($ownView->json('data.0')))->toBe(['id', 'deployment_id', 'trigger', 'result', 'http_status', 'duration_ms', 'checked_at'])
        ->and($ownView->json('data.0.result'))->toBe('failed')
        ->and($ownView->json('data.0.http_status'))->toBe(503);

    $this->actingAs($this->student, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/participants/{$this->enrollment->id}/checks")->assertForbidden();
});

test('regression: a slow check of the previous deployment is dropped once a newer deployment serves, so the status stays right', function (): void {
    $previous = learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    $newer = null;
    $calls = 0;

    Http::fake(function () use (&$calls, &$newer) {
        $calls++;

        if ($calls === 1) {
            // While the request for the previous deployment is in flight, the newer one succeeds and is checked.
            $newer = learnDeployment($this->project, DeploymentStatus::Succeeded, 2);
            app(RunAssignmentCheckAction::class)->handle($this->submission->id, $newer->id, AssignmentCheckTrigger::Deploy);
        }

        return Http::response('', 200);
    });

    $dropped = app(RunAssignmentCheckAction::class)->handle($this->submission->id, $previous->id, AssignmentCheckTrigger::Manual);

    expect($dropped)->toBeNull()
        ->and(AssignmentCheck::query()->pluck('deployment_id')->all())->toBe([$newer->id]);

    $this->actingAs($this->student, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/submission")
        ->assertOk()
        ->assertJsonPath('data.status', 'healthy')
        ->assertJsonPath('data.last_check.deployment_id', $newer->id);
});

test('regression: the status reads the newest check of the latest deployment, even when an older deployment\'s check is newer', function (): void {
    $previous = learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    $latest = learnDeployment($this->project, DeploymentStatus::Succeeded, 2);
    $record = fn (Deployment $deployment, string $result, ?int $status) => AssignmentCheck::query()->create([
        'submission_id' => $this->submission->id, 'deployment_id' => $deployment->id, 'trigger' => AssignmentCheckTrigger::Deploy,
        'result' => $result, 'http_status' => $status, 'duration_ms' => 5, 'checked_at' => now(),
    ]);

    $record($latest, 'failed', 500);
    $record($latest, 'passed', 200);
    $record($previous, 'unreachable', null);

    $this->actingAs($this->student, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/submission")
        ->assertOk()
        ->assertJsonPath('data.status', 'healthy')
        ->assertJsonPath('data.last_check.deployment_id', $previous->id);
    $this->actingAs($this->teacher, 'web')->getJson("/api/v1/app/assignments/{$this->assignment->id}/summary")
        ->assertOk()
        ->assertJsonPath('data.counts.healthy', 1)
        ->assertJsonPath('data.counts.unchecked', 0);
});

test('regression: a Learn error while looking up the submission never fails the deployment', function (): void {
    $exceptions = Exceptions::fake();
    $deployment = Deployment::factory()->create(['project_id' => $this->project->id, 'sequence' => 1, 'status' => DeploymentStatus::HealthChecking]);
    Schema::disableForeignKeyConstraints();
    Schema::drop('assignment_checks');
    Schema::drop('assignment_submissions');

    $result = app(TransitionDeploymentAction::class)->handle($deployment, DeploymentStatus::Succeeded);

    expect($result->status)->toBe(DeploymentStatus::Succeeded)
        ->and($this->project->fresh()->active_deployment_id)->toBe($deployment->id);
    $exceptions->assertReported(QueryException::class);
});

test('regression: a queue that cannot take the check never fails the deployment', function (): void {
    $exceptions = Exceptions::fake();
    $deployment = Deployment::factory()->create(['project_id' => $this->project->id, 'sequence' => 1, 'status' => DeploymentStatus::HealthChecking]);
    // Only the check job fails to queue; the deployment's own broadcasts are not Learn's to break.
    Queue::createPayloadUsing(fn (string $connection, ?string $queue, array $payload): array => $payload['displayName'] === RunAssignmentCheckJob::class
        ? throw new RuntimeException('The queue is down.')
        : []);

    try {
        $result = app(TransitionDeploymentAction::class)->handle($deployment, DeploymentStatus::Succeeded);
    } finally {
        Queue::createPayloadUsing(null);
    }

    expect($result->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($this->project->fresh()->active_deployment_id)->toBe($deployment->id);
    $exceptions->assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The queue is down.');
});

test('regression: a round right after a single check skips that project as rate_limited instead of requesting it again', function (): void {
    Http::fake(['*' => Http::response('', 200)]);
    learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    $url = "/api/v1/app/assignments/{$this->assignment->id}/checks";

    $this->actingAs($this->teacher, 'web')->postJson($url, ['enrollment_id' => $this->enrollment->id])->assertAccepted();
    $this->actingAs($this->teacher, 'web')->postJson($url)
        ->assertAccepted()
        ->assertJsonPath('data.0.outcome', 'skipped')
        ->assertJsonPath('data.0.reason', 'rate_limited');

    Http::assertSentCount(1);
});

test('the check job goes to the configured queue and its timeout fits the 10-second request', function (): void {
    expect((new RunAssignmentCheckJob('a', 'b', AssignmentCheckTrigger::Deploy))->queue)->toBe('default');

    config(['sakala.learn.check_queue' => 'learn-checks']);
    Queue::fake([RunAssignmentCheckJob::class]);
    succeedDeployment($this->project, 1);

    Queue::assertPushedOn('learn-checks', RunAssignmentCheckJob::class);
    expect((new RunAssignmentCheckJob('a', 'b', AssignmentCheckTrigger::Deploy))->timeout)->toBe(15);
});

// ─── Tries again while a new project is not routed yet ──────────────────────
// Staging, 11 December 2026: the first deploy of a new project succeeded
// about 1.5 seconds before the Edge served its route, so the check after it
// always recorded 404.

test('a check after a deploy that answers 404, 502, or 503 tries again and records only the answer once routed', function (): void {
    Http::fakeSequence(CHECK_URL)
        ->push('not routed', 404)
        ->push('bad gateway', 502)
        ->push('starting', 503)
        ->push('ok', 200);

    $deployment = succeedDeployment($this->project, 1);

    Http::assertSentCount(4);
    expect(AssignmentCheck::query()->sole())
        ->deployment_id->toBe($deployment->id)
        ->trigger->toBe(AssignmentCheckTrigger::Deploy)
        ->result->value->toBe('passed')
        ->http_status->toBe(200);
});

test('each try is queued again with the next delay, and nothing is recorded meanwhile', function (int $attempt, int $delay): void {
    Http::fake([CHECK_URL => Http::response('not routed', 404)]);
    $deployment = learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    Queue::fake([RunAssignmentCheckJob::class]);

    $check = app(RunAssignmentCheckAction::class)->handle($this->submission->id, $deployment->id, AssignmentCheckTrigger::Deploy, $attempt);

    expect($check)->toBeNull()
        ->and(AssignmentCheck::query()->count())->toBe(0);
    Queue::assertPushed(RunAssignmentCheckJob::class, fn (RunAssignmentCheckJob $job): bool => $job->submissionId === $this->submission->id
        && $job->deploymentId === $deployment->id
        && $job->trigger === AssignmentCheckTrigger::Deploy
        && $job->attempt === $attempt + 1
        && $job->delay === $delay);
    Queue::assertPushed(RunAssignmentCheckJob::class, 1);
})->with([
    'first try' => [0, 2],
    'second try' => [1, 4],
    'third try' => [2, 8],
    'fourth try' => [3, 16],
]);

test('the tries stay within about 30 seconds and the last one is recorded whatever it answers', function (): void {
    expect(array_sum(AssignmentRules::DEPLOY_CHECK_RETRY_DELAYS_SECONDS))->toBeLessThanOrEqual(30);

    Http::fake([CHECK_URL => Http::response('not found', 404)]);
    $deployment = learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    Queue::fake([RunAssignmentCheckJob::class]);

    app(RunAssignmentCheckAction::class)->handle($this->submission->id, $deployment->id, AssignmentCheckTrigger::Deploy, count(AssignmentRules::DEPLOY_CHECK_RETRY_DELAYS_SECONDS));

    Queue::assertNothingPushed();
    expect(AssignmentCheck::query()->sole())->result->value->toBe('failed')->http_status->toBe(404);
});

test('a path that really answers 404 is recorded as failed after the tries', function (): void {
    Http::fake([CHECK_URL => Http::response('not found', 404)]);

    succeedDeployment($this->project, 1);

    Http::assertSentCount(count(AssignmentRules::DEPLOY_CHECK_RETRY_DELAYS_SECONDS) + 1);
    expect(AssignmentCheck::query()->sole())->result->value->toBe('failed')->http_status->toBe(404);
});

test('other answers, and checks asked for by staff, are recorded at once', function (AssignmentCheckTrigger $trigger, int $status): void {
    Http::fake([CHECK_URL => Http::response('', $status)]);
    $deployment = learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    Queue::fake([RunAssignmentCheckJob::class]);

    app(RunAssignmentCheckAction::class)->handle($this->submission->id, $deployment->id, $trigger);

    Queue::assertNothingPushed();
    expect(AssignmentCheck::query()->sole())->http_status->toBe($status);
})->with([
    'deploy, 200' => [AssignmentCheckTrigger::Deploy, 200],
    'deploy, 500' => [AssignmentCheckTrigger::Deploy, 500],
    'deploy, 401' => [AssignmentCheckTrigger::Deploy, 401],
    'manual, 404' => [AssignmentCheckTrigger::Manual, 404],
    'manual, 503' => [AssignmentCheckTrigger::Manual, 503],
]);

test('a try queued for a deployment that no longer serves the project stops without a request', function (): void {
    Http::fake([CHECK_URL => Http::response('ok', 200)]);
    $old = learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    learnDeployment($this->project, DeploymentStatus::Succeeded, 2);

    (new RunAssignmentCheckJob($this->submission->id, $old->id, AssignmentCheckTrigger::Deploy, 2))->handle(app(RunAssignmentCheckAction::class));

    Http::assertNothingSent();
    expect(AssignmentCheck::query()->count())->toBe(0);
});

test('a job queued before tries existed runs as the first try', function (): void {
    Http::fake([CHECK_URL => Http::response('ok', 200)]);
    $deployment = learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    // The previous release serialized these four keys and no `attempt`.
    $old = sprintf(
        'O:36:"App\\Jobs\\Learn\\RunAssignmentCheckJob":4:{s:12:"submissionId";s:36:"%s";s:12:"deploymentId";s:36:"%s";s:7:"trigger";E:39:"App\\Enums\\AssignmentCheckTrigger:Deploy";s:5:"queue";s:7:"default";}',
        $this->submission->id,
        $deployment->id,
    );

    $job = unserialize($old);
    expect($job)->toBeInstanceOf(RunAssignmentCheckJob::class)
        ->and(unserialize(serialize(new RunAssignmentCheckJob('a', 'b', AssignmentCheckTrigger::Deploy, 3)))->attempt)->toBe(3);

    expect($job->attempt)->toBe(0);
    $job->handle(app(RunAssignmentCheckAction::class));
    expect(AssignmentCheck::query()->sole()->http_status)->toBe(200);
});

test('a try queued for a project that went to sleep stops without a request', function (): void {
    Http::fake([CHECK_URL => Http::response('ok', 200)]);
    $deployment = learnDeployment($this->project, DeploymentStatus::Succeeded, 1);
    $this->project->update(['runtime_status' => RuntimeStatus::Sleeping]);

    (new RunAssignmentCheckJob($this->submission->id, $deployment->id, AssignmentCheckTrigger::Deploy, 2))->handle(app(RunAssignmentCheckAction::class));

    Http::assertNothingSent();
    expect(AssignmentCheck::query()->count())->toBe(0);
});
