<?php

declare(strict_types=1);

use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\DeploymentBuildMode;
use App\Enums\DeploymentStatus;
use App\Enums\GithubInstallationStatus;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Enums\UsageSignalType;
use App\Enums\UserRole;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\AuditEvent;
use App\Models\Classroom;
use App\Models\Deployment;
use App\Models\GithubInstallation;
use App\Models\LimitProfile;
use App\Models\OAuthAccount;
use App\Models\Project;
use App\Models\UsageSignalRecord;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Learn\ClassroomRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/*
 * Batas agregat kelas (ADR-026 §4, irisan A4): container yang berjalan dan
 * build per jam semua ruang peserta satu kelas, dari profil host.
 */

const CLASS_LIMIT_SHA = '0123456789abcdef0123456789abcdef01234567';

beforeEach(function (): void {
    config(['sakala.learn.enabled' => true]);
    Queue::fake();
    Http::fake([
        'api.github.com/repos/*/commits*' => Http::response([
            ['sha' => CLASS_LIMIT_SHA, 'commit' => ['message' => 'feat: kelas']],
        ], 200),
        // The push test's repository, read with the owner's token.
        'api.github.com/repositories/778' => Http::response(['id' => 778]),
        '*' => Http::response([], 404),
    ]);

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher, [
        'max_classroom_active_containers' => 2,
        'max_classroom_builds_per_hour' => 10,
    ]);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);
    $this->node = idleSleepNode();
});

/**
 * A participant of the test class and the seat they own.
 *
 * @return array{User, Workspace}
 */
function classLimitSeat(object $test): array
{
    $participant = User::factory()->create();

    return [$participant, learnJoin($participant, $test->token)];
}

/** A project of $seat that has never been deployed. */
function classLimitProject(Workspace $seat, User $owner, array $attributes = []): Project
{
    return Project::factory()->inWorkspace($seat, $owner)->create(['branch' => 'main', ...$attributes]);
}

/** A project of $seat that runs one container on $node. */
function classLimitRunningProject(Workspace $seat, User $owner, AgentNode $node): Project
{
    $project = classLimitProject($seat, $owner);
    learnDeployment($project, DeploymentStatus::Succeeded, 1, ['agent_node_id' => $node->id, 'created_at' => now()->subHours(3)]);

    return $project->fresh();
}

/** A seat that runs one container, $count times. */
function classLimitRunningSeats(object $test, int $count): void
{
    for ($i = 0; $i < $count; $i++) {
        [$owner, $seat] = classLimitSeat($test);
        classLimitRunningProject($seat, $owner, $test->node);
    }
}

function classLimitDeploy(object $test, User $user, Project $project): TestResponse
{
    return $test->actingAs($user, 'web')->postJson("/api/v1/app/projects/{$project->id}/deployments", ['branch' => 'main']);
}

/** A project of $seat asleep on $node, its container kept. */
function classLimitSleepingProject(Workspace $seat, User $owner, AgentNode $node): Project
{
    $project = classLimitProject($seat, $owner, ['status' => ProjectStatus::Active]);
    $deployment = learnDeployment($project, DeploymentStatus::Succeeded, 1, ['agent_node_id' => $node->id, 'created_at' => now()->subHours(3)]);
    $project->update(['runtime_status' => RuntimeStatus::Sleeping]);
    idleSleepCommand($project, $deployment, AgentCommandStatus::Succeeded, ['completed_at' => now()->subMinutes(30)]);

    return $project->fresh();
}

// ─── Running containers ──────────────────────────────────────────────────────

test('a seat cannot start a container past the class limit, and the refusal speaks of the class', function (): void {
    classLimitRunningSeats($this, 2);
    [$owner, $seat] = classLimitSeat($this);
    $project = classLimitProject($seat, $owner);

    classLimitDeploy($this, $owner, $project)
        ->assertStatus(422)
        ->assertExactJson([
            'message' => 'Kelas sedang menjalankan 2 dari 2 aplikasi. Coba deploy lagi beberapa menit lagi; aplikasi yang tidak dibuka tidur sendiri setelah 10 menit.',
            'code' => 'CLASSROOM_CONTAINER_LIMIT',
            'limit' => 2,
            'in_use' => 2,
        ]);

    expect(Deployment::query()->where('project_id', $project->id)->count())->toBe(0)
        ->and(AgentCommand::query()->where('project_id', $project->id)->count())->toBe(0);

    $signal = UsageSignalRecord::query()->where('signal_type', UsageSignalType::RejectedLimits)->sole();

    expect($signal->scope)->toBe('classroom')
        ->and($signal->tags)->toBe(['limit_name' => 'max_classroom_active_containers']);
});

test('below the class limit a seat deploys', function (): void {
    classLimitRunningSeats($this, 1);
    [$owner, $seat] = classLimitSeat($this);

    classLimitDeploy($this, $owner, classLimitProject($seat, $owner))->assertCreated();
});

test('a deployment still queued holds its class slot', function (): void {
    classLimitRunningSeats($this, 1);
    [$first, $firstSeat] = classLimitSeat($this);
    classLimitDeploy($this, $first, classLimitProject($firstSeat, $first))->assertCreated();
    [$second, $secondSeat] = classLimitSeat($this);

    classLimitDeploy($this, $second, classLimitProject($secondSeat, $second))
        ->assertStatus(422)
        ->assertJsonPath('code', 'CLASSROOM_CONTAINER_LIMIT')
        ->assertJsonPath('in_use', 2);
});

test('a redeploy of a project that already runs needs no free class slot', function (): void {
    classLimitRunningSeats($this, 1);
    [$owner, $seat] = classLimitSeat($this);
    $running = classLimitRunningProject($seat, $owner, $this->node);

    classLimitDeploy($this, $owner, $running)->assertCreated();
});

test('a rollback is held to the class limit like any deployment', function (): void {
    [$owner, $seat] = classLimitSeat($this);
    $project = classLimitProject($seat, $owner);
    // Two versions deployed while the class had room, then the project falls asleep.
    $earlier = rollbackSucceed(rollbackDeploy($project, $owner, str_repeat('a', 40)));
    rollbackSucceed(rollbackDeploy($project, $owner, str_repeat('b', 40)));
    $project->fresh()->update(['runtime_status' => RuntimeStatus::Sleeping]);
    classLimitRunningSeats($this, 2);

    // Going back starts its container again, and the class is full.
    $this->actingAs($owner, 'web')->postJson(rollbackUrl($project, $earlier))
        ->assertStatus(422)
        ->assertJsonPath('code', 'CLASSROOM_CONTAINER_LIMIT')
        ->assertJsonPath('in_use', 2);

    expect(Deployment::query()->where('project_id', $project->id)->count())->toBe(2);
});

test('the class limits never apply to a personal workspace or a team, the host included', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update([
        'max_classroom_active_containers' => 0,
        'max_classroom_builds_per_hour' => 1,
    ]);
    [$participant, $seat] = classLimitSeat($this);

    // A seat of the class cannot run anything now ...
    classLimitDeploy($this, $participant, classLimitProject($seat, $participant))
        ->assertStatus(422)
        ->assertJsonPath('code', 'CLASSROOM_CONTAINER_LIMIT')
        ->assertJsonPath('limit', 0);

    // ... but the participant's personal workspace and the host team deploy as usual.
    $personal = Project::factory()->inWorkspace($participant->personalWorkspace()->firstOrFail(), $participant)->create(['branch' => 'main']);
    $hostProject = Project::factory()->inWorkspace($this->host, $this->teacher)->create(['branch' => 'main']);
    Deployment::factory()->for($hostProject)->create(['status' => DeploymentStatus::Failed, 'sequence' => 1, 'created_at' => now()->subMinutes(5)]);

    classLimitDeploy($this, $participant, $personal)->assertCreated();
    classLimitDeploy($this, $this->teacher, $hostProject)->assertCreated();
});

test('an admin acting on a seat is not held to the class limit, as with the workspace limit', function (): void {
    classLimitRunningSeats($this, 2);
    [$owner, $seat] = classLimitSeat($this);
    $admin = User::factory()->create(['role' => UserRole::Admin]);

    classLimitDeploy($this, $admin, classLimitProject($seat, $owner))->assertCreated();
});

test('a null class limit follows the installation default, and an empty one the built-in default', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update([
        'max_classroom_active_containers' => null,
        'max_classroom_builds_per_hour' => null,
    ]);
    $host = $this->host->fresh();
    $rules = app(ClassroomRules::class);

    config(['sakala.learn.default_max_active_containers' => '', 'sakala.learn.default_max_builds_per_hour' => '']);

    expect($rules->maxActiveContainersFor($host))->toBe(ClassroomRules::DEFAULT_MAX_ACTIVE_CONTAINERS)
        ->and(ClassroomRules::DEFAULT_MAX_ACTIVE_CONTAINERS)->toBe(3)
        ->and($rules->maxBuildsPerHourFor($host))->toBe(ClassroomRules::DEFAULT_MAX_BUILDS_PER_HOUR)
        ->and(ClassroomRules::DEFAULT_MAX_BUILDS_PER_HOUR)->toBe(20);

    // 0 from the installation: no seat container runs, and no class build limit.
    config(['sakala.learn.default_max_active_containers' => '0', 'sakala.learn.default_max_builds_per_hour' => '0']);

    expect($rules->maxActiveContainersFor($host))->toBe(0)
        ->and($rules->maxBuildsPerHourFor($host))->toBeNull();

    // A host without a profile follows the installation too.
    $bare = Workspace::factory()->ownedBy($this->teacher)->create();
    config(['sakala.learn.default_max_active_containers' => '1']);

    expect($rules->maxActiveContainersFor($bare))->toBe(1);

    // Enforced through the same path: 1 from the installation.
    classLimitRunningSeats($this, 1);
    [$owner, $seat] = classLimitSeat($this);

    classLimitDeploy($this, $owner, classLimitProject($seat, $owner))
        ->assertStatus(422)
        ->assertJsonPath('limit', 1)
        ->assertJsonPath('in_use', 1);
});

// ─── Wake, unsuspend, and restart ────────────────────────────────────────────

test('waking a seat project past the class limit is refused from the Console, and the public wake tells nothing', function (): void {
    classLimitRunningSeats($this, 2);
    [$owner, $seat] = classLimitSeat($this);
    $sleeping = classLimitSleepingProject($seat, $owner, $this->node);

    $this->actingAs($owner, 'web')->postJson("/api/v1/app/projects/{$sleeping->id}/wake")
        ->assertStatus(422)
        ->assertExactJson([
            'message' => 'Kelas sedang menjalankan 2 dari 2 aplikasi. Proyek ini belum bisa dibangunkan. Coba lagi beberapa menit lagi; aplikasi yang tidak dibuka tidur sendiri setelah 10 menit.',
            'code' => 'CLASSROOM_CONTAINER_LIMIT',
            'limit' => 2,
            'in_use' => 2,
        ]);

    // The sleeping page: the same answer as a full workspace, without counts.
    auth()->forgetGuards();
    $this->postJson("/api/v1/public/projects/{$sleeping->slug}/wake")
        ->assertStatus(409)
        ->assertExactJson([
            'message' => 'Proyek ini belum bisa dibangunkan karena workspace-nya sudah menjalankan proyek sebanyak batasnya. Hapus proyek yang tidak dipakai atau tunggu sampai ada proyek yang tidur, lalu coba lagi.',
            'code' => 'PROJECT_WAKE_LIMIT_EXCEEDED',
        ]);

    expect(AgentCommand::query()->where('type', AgentCommandType::WakeProject)->count())->toBe(0);
});

test('a seat project wakes while the class has a free slot', function (): void {
    classLimitRunningSeats($this, 1);
    [$owner, $seat] = classLimitSeat($this);
    $sleeping = classLimitSleepingProject($seat, $owner, $this->node);

    $this->actingAs($owner, 'web')->postJson("/api/v1/app/projects/{$sleeping->id}/wake")->assertStatus(202);

    expect(AgentCommand::query()->where('type', AgentCommandType::WakeProject)->sole()->project_id)->toBe($sleeping->id);
});

test('a restart is never refused by the class limit: the project already holds its containers', function (): void {
    classLimitRunningSeats($this, 1);
    [$owner, $seat] = classLimitSeat($this);
    $running = classLimitRunningProject($seat, $owner, $this->node);

    // The class is full with this project counted in it ...
    [$other, $otherSeat] = classLimitSeat($this);
    classLimitDeploy($this, $other, classLimitProject($otherSeat, $other))
        ->assertStatus(422)
        ->assertJsonPath('in_use', 2);

    // ... and restarting it changes nothing in that count.
    $this->actingAs($owner, 'web')->postJson("/api/v1/app/projects/{$running->id}/restart")->assertStatus(202);

    expect(AgentCommand::query()->where('type', AgentCommandType::RestartProject)->sole()->project_id)->toBe($running->id);
});

test('regression: a wake the node has not finished holds its class slot against a second wake', function (): void {
    classLimitRunningSeats($this, 1);
    [$first, $firstSeat] = classLimitSeat($this);
    [$second, $secondSeat] = classLimitSeat($this);
    $waking = classLimitSleepingProject($firstSeat, $first, $this->node);
    $sleeping = classLimitSleepingProject($secondSeat, $second, $this->node);

    $this->actingAs($first, 'web')->postJson("/api/v1/app/projects/{$waking->id}/wake")->assertStatus(202);

    // The node has not answered: the project still reads `sleeping`.
    expect($waking->fresh()->runtime_status)->toBe(RuntimeStatus::Sleeping);

    $this->actingAs($second, 'web')->postJson("/api/v1/app/projects/{$sleeping->id}/wake")
        ->assertStatus(422)
        ->assertJsonPath('code', 'CLASSROOM_CONTAINER_LIMIT')
        ->assertJsonPath('in_use', 2);

    expect(AgentCommand::query()->where('type', AgentCommandType::WakeProject)->count())->toBe(1);
});

test('regression: a wake the node has not finished holds its class slot against a deployment', function (): void {
    classLimitRunningSeats($this, 1);
    [$first, $firstSeat] = classLimitSeat($this);
    $waking = classLimitSleepingProject($firstSeat, $first, $this->node);
    [$other, $otherSeat] = classLimitSeat($this);
    $project = classLimitProject($otherSeat, $other);

    $this->actingAs($first, 'web')->postJson("/api/v1/app/projects/{$waking->id}/wake")->assertStatus(202);

    classLimitDeploy($this, $other, $project)
        ->assertStatus(422)
        ->assertJsonPath('code', 'CLASSROOM_CONTAINER_LIMIT')
        ->assertJsonPath('in_use', 2);
});

test('a wake that failed, expired, or was cancelled gives its class slot back', function (AgentCommandStatus $ended): void {
    classLimitRunningSeats($this, 1);
    [$first, $firstSeat] = classLimitSeat($this);
    [$second, $secondSeat] = classLimitSeat($this);
    $waking = classLimitSleepingProject($firstSeat, $first, $this->node);
    $sleeping = classLimitSleepingProject($secondSeat, $second, $this->node);
    $this->actingAs($first, 'web')->postJson("/api/v1/app/projects/{$waking->id}/wake")->assertStatus(202);

    AgentCommand::query()->where('type', AgentCommandType::WakeProject)->update(['status' => $ended]);

    $this->actingAs($second, 'web')->postJson("/api/v1/app/projects/{$sleeping->id}/wake")->assertStatus(202);
})->with([
    'failed' => [AgentCommandStatus::Failed],
    'expired' => [AgentCommandStatus::Expired],
    'cancelled' => [AgentCommandStatus::Cancelled],
]);

test('a seat deployment looks its class up once: under the lock, not again for each check', function (): void {
    [$owner, $seat] = classLimitSeat($this);
    $project = classLimitProject($seat, $owner);

    DB::flushQueryLog();
    DB::enableQueryLog();
    classLimitDeploy($this, $owner, $project)->assertCreated();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    $classLookups = $queries->filter(fn (string $sql): bool => str_starts_with($sql, 'select "classroom_id" from "classroom_enrollments"'));
    $classReads = $queries->filter(fn (string $sql): bool => str_starts_with($sql, 'select * from "classrooms"'));

    expect($classLookups)->toHaveCount(1)
        ->and($classReads)->toHaveCount(1);
});

// ─── Builds per hour ─────────────────────────────────────────────────────────

test('the class counts the builds of every seat in the rolling hour and says when the next one fits', function (): void {
    $this->freezeTime();
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update([
        'max_classroom_active_containers' => 10,
        'max_classroom_builds_per_hour' => 2,
    ]);
    [$first, $firstSeat] = classLimitSeat($this);
    [$second, $secondSeat] = classLimitSeat($this);
    $firstProject = classLimitProject($firstSeat, $first);
    $deleted = classLimitProject($secondSeat, $second);

    // Counted: a build 10 minutes ago, and one 30 minutes ago of a project deleted since.
    Deployment::factory()->for($firstProject)->create(['status' => DeploymentStatus::Failed, 'sequence' => 1, 'created_at' => now()->subMinutes(10)]);
    Deployment::factory()->for($deleted)->create(['status' => DeploymentStatus::Failed, 'sequence' => 1, 'created_at' => now()->subMinutes(30)]);
    $deleted->delete();
    // Not counted: one that reused an image, and one older than an hour.
    Deployment::factory()->for($firstProject)->create(['status' => DeploymentStatus::Succeeded, 'sequence' => 2, 'build_mode' => DeploymentBuildMode::Reused, 'created_at' => now()->subMinutes(5)]);
    Deployment::factory()->for($firstProject)->create(['status' => DeploymentStatus::Failed, 'sequence' => 3, 'created_at' => now()->subMinutes(61)]);

    [$third, $thirdSeat] = classLimitSeat($this);
    $project = classLimitProject($thirdSeat, $third);

    classLimitDeploy($this, $third, $project)
        ->assertStatus(429)
        ->assertHeader('Retry-After', '1800')
        ->assertExactJson([
            'message' => 'Kelas ini sudah menjalankan 2 build dalam 60 menit terakhir, dan itu batas kelas. Coba deploy sekitar 30 menit lagi.',
            'code' => 'CLASSROOM_BUILD_LIMIT',
            'limit' => 2,
            'in_use' => 2,
            'retry_after' => 1800,
        ]);

    expect(Deployment::query()->where('project_id', $project->id)->count())->toBe(0)
        ->and(UsageSignalRecord::query()->where('signal_type', UsageSignalType::RejectedLimits)->sole()->tags)
        ->toBe(['limit_name' => 'max_classroom_builds_per_hour']);

    // Once the oldest counted build leaves the window, the seat builds again.
    $this->travel(1801)->seconds();

    classLimitDeploy($this, $third, $project)->assertCreated();
});

test('a seat\'s own build limit answers first, with its own code', function (): void {
    LimitProfile::query()->whereKey($this->host->limit_profile_id)->update(['max_classroom_builds_per_hour' => 1]);
    LimitProfile::query()->whereKey(LimitProfile::query()->whereKey($this->host->limit_profile_id)->value('classroom_seat_limit_profile_id'))
        ->update(['max_builds_per_hour' => 1]);
    [$owner, $seat] = classLimitSeat($this);
    $project = classLimitProject($seat, $owner);
    Deployment::factory()->for($project)->create(['status' => DeploymentStatus::Failed, 'sequence' => 1, 'created_at' => now()->subMinutes(5)]);

    classLimitDeploy($this, $owner, $project)
        ->assertStatus(422)
        ->assertJsonPath('code', 'BUILD_RATE_LIMIT_EXCEEDED');
});

// ─── Push ────────────────────────────────────────────────────────────────────

test('a push to a seat project past the class limit is skipped, and the webhook still succeeds', function (): void {
    config()->set('services.github_app.webhook_secret', 'webhook-secret');
    classLimitRunningSeats($this, 2);
    [$owner, $seat] = classLimitSeat($this);
    OAuthAccount::factory()->for($owner)->create(['provider' => 'github', 'access_token' => 'owner-token']);
    $installation = GithubInstallation::query()->create([
        'github_installation_id' => 43,
        'account_id' => 101,
        'account_login' => 'kelas',
        'account_type' => 'Organization',
        'repository_selection' => 'selected',
        'permissions' => ['contents' => 'read'],
        'status' => GithubInstallationStatus::Active,
    ]);
    $installation->users()->attach($owner->id, ['last_verified_at' => now()]);
    $project = classLimitProject($seat, $owner, [
        'github_installation_id' => $installation->id,
        'github_repository_id' => 778,
        'auto_deploy' => true,
    ]);
    $body = json_encode([
        'ref' => 'refs/heads/main',
        'after' => CLASS_LIMIT_SHA,
        'deleted' => false,
        'repository' => ['id' => 778],
        'installation' => ['id' => 43],
        'head_commit' => ['message' => 'feat: tugas'],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', route('api.v1.webhooks.github'), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_GITHUB_DELIVERY' => 'a47ac10b-58cc-4372-a567-0e02b2c3d479',
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'webhook-secret'),
    ], $body)->assertOk();

    expect(Deployment::query()->where('project_id', $project->id)->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'project.auto_deploy_skipped')->sole()->metadata)
        ->toBe(['reason' => 'active_container_limit', 'commit_sha' => CLASS_LIMIT_SHA]);
});

test('a push to a full class that has ended is skipped as classroom_archived: the class gate (#238) answers before the class limits (#237)', function (): void {
    config()->set('services.github_app.webhook_secret', 'webhook-secret');
    classLimitRunningSeats($this, 2);
    [$owner, $seat] = classLimitSeat($this);
    OAuthAccount::factory()->for($owner)->create(['provider' => 'github', 'access_token' => 'owner-token']);
    $installation = GithubInstallation::query()->create([
        'github_installation_id' => 44,
        'account_id' => 101,
        'account_login' => 'kelas',
        'account_type' => 'Organization',
        'repository_selection' => 'selected',
        'permissions' => ['contents' => 'read'],
        'status' => GithubInstallationStatus::Active,
    ]);
    $installation->users()->attach($owner->id, ['last_verified_at' => now()]);
    $project = classLimitProject($seat, $owner, [
        'github_installation_id' => $installation->id,
        'github_repository_id' => 778,
        'auto_deploy' => true,
    ]);
    $this->classroom->forceFill(['ends_at' => now()->subMinute()])->save();
    $body = json_encode([
        'ref' => 'refs/heads/main',
        'after' => CLASS_LIMIT_SHA,
        'deleted' => false,
        'repository' => ['id' => 778],
        'installation' => ['id' => 44],
        'head_commit' => ['message' => 'feat: tugas'],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', route('api.v1.webhooks.github'), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_GITHUB_DELIVERY' => 'b47ac10b-58cc-4372-a567-0e02b2c3d479',
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'webhook-secret'),
    ], $body)->assertOk();

    expect(Deployment::query()->where('project_id', $project->id)->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'project.auto_deploy_skipped')->sole()->metadata)
        ->toBe(['reason' => 'classroom_archived', 'commit_sha' => CLASS_LIMIT_SHA]);
});

test('the class limit counts only the seats of that class', function (): void {
    classLimitRunningSeats($this, 2);
    // Another class on the same host, with its own seats.
    $other = learnClassroom($this->teacher, $this->host, ['name' => 'Kelas B']);
    $otherToken = learnJoinToken($this->teacher, $other);
    $participant = User::factory()->create();
    $seat = learnJoin($participant, $otherToken);

    expect(Classroom::query()->count())->toBe(2);

    classLimitDeploy($this, $participant, classLimitProject($seat, $participant))->assertCreated();
});
