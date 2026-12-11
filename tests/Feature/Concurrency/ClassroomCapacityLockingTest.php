<?php

declare(strict_types=1);

use App\Actions\Assignment\LinkAssignmentProjectAction;
use App\Actions\Classroom\JoinClassroomAction;
use App\Actions\Deployment\CreateDeploymentAction;
use App\Actions\Project\RequestProjectWakeAction;
use App\Data\Deployment\CreateDeploymentData;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\DeploymentStatus;
use App\Enums\RuntimeStatus;
use App\Enums\WorkspaceRole;
use App\Exceptions\Classroom\ClassroomContainerLimitException;
use App\Exceptions\Runtime\ProjectWakeLimitExceededException;
use App\Models\AgentCommand;
use App\Models\AssignmentSubmission;
use App\Models\ClassroomStaff;
use App\Models\Deployment;
use App\Models\LimitProfile;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;

/*
 * The class limits under concurrent requests (ADR-026 §4, slice A4), on
 * PostgreSQL. Lock order of every path that changes what a class runs:
 * users, workspaces, classrooms, limit_profiles, projects
 * (ClassroomCapacity). A deployment locks its seat FOR NO KEY UPDATE, then
 * the class FOR NO KEY UPDATE, then the project; a wake locks the class,
 * then the project.
 */

/** How long the other process may take to boot and finish or reach a lock wait. */
const LEARN_PROCESS_DEADLINE_SECONDS = 20;

/** Between two looks at pg_stat_activity. */
const LEARN_PROCESS_POLL_MICROSECONDS = 50_000;

/** Upper bound for the whole other process. */
const LEARN_PROCESS_TIMEOUT_SECONDS = 60;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    config(['sakala.learn.enabled' => true]);
    Queue::fake();
    Notification::fake();

    $this->teacher = User::factory()->create();
    $this->host = learnHost($this->teacher, ['max_classroom_active_containers' => 2]);
    $this->classroom = learnClassroom($this->teacher, $this->host);
    $this->token = learnJoinToken($this->teacher, $this->classroom);
    $this->node = idleSleepNode();
});

/** @return array{User, Workspace, Project} */
function capacitySeat(object $test): array
{
    $participant = User::factory()->create();
    $seat = learnJoin($participant, $test->token);

    return [$participant, $seat, Project::factory()->inWorkspace($seat, $participant)->create(['branch' => 'main'])];
}

/** A seat whose project runs one container. */
function capacityRunningSeat(object $test): Project
{
    [, , $project] = capacitySeat($test);
    learnDeployment($project, DeploymentStatus::Succeeded, 1, ['agent_node_id' => $test->node->id]);

    return $project->fresh();
}

function capacityDeploy(Project $project, User $user): Deployment
{
    return app(CreateDeploymentAction::class)->handle(
        $project->fresh(),
        $user,
        new CreateDeploymentData(branch: 'main', commit_sha: str_repeat('a', 40), commit_message: 'feat: tugas'),
    );
}

/**
 * Starts one Learn action in another process (tests/Support/Concurrency/learn.php)
 * and returns once it has finished, or once its session waits for a row
 * lock, whichever comes first, with which of the two it was.
 *
 * @param  array<string, mixed>  $input
 * @return array{Process, 'finished'|'waiting'}
 */
function learnProcess(array $input): array
{
    $process = new Process(
        [PHP_BINARY, base_path('tests/Support/Concurrency/learn.php'), json_encode($input, JSON_THROW_ON_ERROR)],
        timeout: LEARN_PROCESS_TIMEOUT_SECONDS,
    );
    $process->start();

    $observer = 'pgsql_observer';
    config(["database.connections.{$observer}" => config('database.connections.'.DB::getDefaultConnection())]);
    DB::purge($observer);

    $deadline = microtime(true) + LEARN_PROCESS_DEADLINE_SECONDS;

    try {
        while (microtime(true) < $deadline) {
            if (! $process->isRunning()) {
                return [$process, 'finished'];
            }

            $waiting = DB::connection($observer)->selectOne(
                "select count(*) as waiting from pg_stat_activity where datname = current_database() and wait_event_type = 'Lock' and pid <> pg_backend_pid()",
            );

            if ((int) $waiting->waiting > 0) {
                return [$process, 'waiting'];
            }

            usleep(LEARN_PROCESS_POLL_MICROSECONDS);
        }
    } finally {
        DB::purge($observer);
    }

    $process->stop();

    throw new RuntimeException('The other process neither finished nor waited for a lock.');
}

/**
 * Runs $then right after the first query of this session that matches all
 * of $fragments, while its transaction holds what it locked so far. Returns
 * how often a query matching $fragments ran: more than once means the
 * transaction was run again after a deadlock.
 *
 * @param  list<string>  $fragments
 */
function afterQuery(array $fragments, Closure $then): Closure
{
    $count = 0;
    $fired = false;

    DB::listen(function (QueryExecuted $query) use ($fragments, $then, &$count, &$fired): void {
        foreach ($fragments as $fragment) {
            if (! str_contains($query->sql, $fragment)) {
                return;
            }
        }

        $count++;

        if (! $fired) {
            $fired = true;
            $then();
        }
    });

    return function () use (&$count): int {
        return $count;
    };
}

/** @return array{attempts: int} */
function learnProcessResult(Process $process): array
{
    $process->wait();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput().$process->getOutput());

    /** @var array{attempts: int} */
    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

// ─── The last slot ───────────────────────────────────────────────────────────

test('two seats deploying into the last class slot at once: exactly one gets it', function (): void {
    capacityRunningSeat($this);
    [$first, , $firstProject] = capacitySeat($this);
    [$second, , $secondProject] = capacitySeat($this);

    $blocked = whileTransactionHoldsLocks(
        fn () => capacityDeploy($firstProject, $first),
        fn () => capacityDeploy($secondProject, $second),
    );

    // Different seats: only the class row makes the second one wait.
    expect(lockTimeoutTable($blocked))->toBe('classrooms')
        ->and(fn () => capacityDeploy($secondProject, $second))->toThrow(ClassroomContainerLimitException::class)
        ->and(Deployment::query()->where('project_id', $firstProject->id)->count())->toBe(1)
        ->and(Deployment::query()->where('project_id', $secondProject->id)->count())->toBe(0);
});

test('a wake and a deployment in two seats are counted one at a time', function (): void {
    capacityRunningSeat($this);
    [$first, , $firstProject] = capacitySeat($this);
    [$sleeper, , $sleeping] = capacitySeat($this);
    $kept = learnDeployment($sleeping, DeploymentStatus::Succeeded, 1, ['agent_node_id' => $this->node->id]);
    $sleeping->update(['runtime_status' => RuntimeStatus::Sleeping]);
    idleSleepCommand($sleeping, $kept, AgentCommandStatus::Succeeded, ['completed_at' => now()->subMinutes(30)]);
    $wake = app(RequestProjectWakeAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => capacityDeploy($firstProject, $first),
        fn () => $wake->handle($sleeping->fresh(), $sleeper),
    );

    expect(lockTimeoutTable($blocked))->toBe('classrooms')
        ->and(fn () => $wake->handle($sleeping->fresh(), $sleeper))->toThrow(ClassroomContainerLimitException::class);
});

/** A project of a new seat asleep on the test node, with its participant. @return array{User, Project} */
function capacitySleepingSeat(object $test): array
{
    [$participant, , $project] = capacitySeat($test);
    $kept = learnDeployment($project, DeploymentStatus::Succeeded, 1, ['agent_node_id' => $test->node->id]);
    $project->update(['runtime_status' => RuntimeStatus::Sleeping]);
    idleSleepCommand($project, $kept, AgentCommandStatus::Succeeded, ['completed_at' => now()->subMinutes(30)]);

    return [$participant, $project->fresh()];
}

test('two wakes in two seats at once: the second waits on the class, then sees the first wake', function (): void {
    capacityRunningSeat($this);
    [$first, $firstProject] = capacitySleepingSeat($this);
    [$second, $secondProject] = capacitySleepingSeat($this);
    $wake = app(RequestProjectWakeAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $wake->handle($firstProject, $first),
        fn () => $wake->handle($secondProject, $second),
    );

    // The first wake is not complete (the project still sleeps), yet it holds its slot.
    expect(lockTimeoutTable($blocked))->toBe('classrooms')
        ->and($firstProject->fresh()->runtime_status)->toBe(RuntimeStatus::Sleeping)
        ->and(fn () => $wake->handle($secondProject->fresh(), $second))->toThrow(ClassroomContainerLimitException::class)
        ->and(AgentCommand::query()->where('type', AgentCommandType::WakeProject)->count())->toBe(1);
});

test('two wakes in one ordinary workspace at once: the second waits on the workspace, then sees the first wake', function (): void {
    $owner = User::factory()->create();
    $workspace = $owner->personalWorkspace()->firstOrFail();
    $workspace->update(['limit_profile_id' => LimitProfile::factory()->create(['max_active_containers' => 1])->id]);
    [$firstProject] = sleepingIdleProject($this->node, ['workspace_id' => $workspace->id], owner: $owner);
    [$secondProject] = sleepingIdleProject($this->node, ['workspace_id' => $workspace->id], owner: $owner);
    $wake = app(RequestProjectWakeAction::class);

    $blocked = whileTransactionHoldsLocks(
        fn () => $wake->handle($firstProject, $owner),
        fn () => $wake->handle($secondProject, $owner),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(fn () => $wake->handle($secondProject->fresh(), $owner))->toThrow(ProjectWakeLimitExceededException::class)
        ->and(AgentCommand::query()->where('type', AgentCommandType::WakeProject)->count())->toBe(1);
});

// ─── Lock order against the other class paths ────────────────────────────────

/*
 * Adding staff holds the class and inserts `viewer` rows into every seat,
 * whose foreign keys take FOR KEY SHARE on the seat rows. A deployment that
 * held its seat FOR UPDATE and then waited for the class would deadlock with
 * it; FOR NO KEY UPDATE lets the insert through, so staff is added while the
 * deployment waits for nothing it does not get.
 */
test('adding staff while a seat deploys does not deadlock', function (): void {
    [$participant, $seat, $project] = capacitySeat($this);
    $mentor = User::factory()->create();
    addWorkspaceMember($this->host, $mentor, WorkspaceRole::Member);
    $process = null;
    $state = null;

    $seatLocks = afterQuery(['from "workspaces"', ' for '], function () use (&$process, &$state, $mentor): void {
        [$process, $state] = learnProcess([
            'action' => 'add_staff',
            'classroom_id' => $this->classroom->id,
            'actor_id' => $this->teacher->id,
            'user_id' => $mentor->id,
        ]);
    });

    try {
        $deployment = capacityDeploy($project, $participant);
    } finally {
        $result = $process === null ? null : learnProcessResult($process);
    }

    expect($state)->toBe('finished')
        ->and($result)->toBe(['attempts' => 1])
        ->and($seatLocks())->toBe(1)
        ->and($deployment->status)->toBe(DeploymentStatus::Queued)
        ->and(ClassroomStaff::query()->where('classroom_id', $this->classroom->id)->where('user_id', $mentor->id)->exists())->toBeTrue()
        ->and(WorkspaceMember::query()->where('workspace_id', $seat->id)->where('user_id', $mentor->id)->value('role'))->toBe(WorkspaceRole::Viewer);
});

test('a seat deploying while someone joins the class waits for the join, then goes through', function (): void {
    [$participant, , $project] = capacitySeat($this);
    $joining = User::factory()->create();
    $process = null;
    $state = null;

    $classLocks = afterQuery(['from "classrooms"', 'for update'], function () use (&$process, &$state, $project, $participant): void {
        [$process, $state] = learnProcess([
            'action' => 'deploy',
            'project_id' => $project->id,
            'user_id' => $participant->id,
        ]);
    });

    try {
        app(JoinClassroomAction::class)->handle($joining, $this->token, null);
    } finally {
        $result = $process === null ? null : learnProcessResult($process);
    }

    expect($state)->toBe('waiting')
        ->and($result)->toBe(['attempts' => 1])
        ->and($classLocks())->toBe(1)
        ->and(Deployment::query()->where('project_id', $project->id)->count())->toBe(1)
        ->and(Workspace::query()->where('type', 'class_seat')->count())->toBe(2);
});

test('linking and submitting while the same project deploys does not deadlock', function (): void {
    [$participant, , $project] = capacitySeat($this);
    learnDeployment($project, DeploymentStatus::Succeeded, 1, ['agent_node_id' => $this->node->id]);
    $assignment = learnAssignment($this->teacher, $this->classroom);
    $process = null;
    $state = null;

    // The deployment holds the seat, the class, and the project.
    $projectLocks = afterQuery(['from "projects"', 'for update'], function () use (&$process, &$state, $assignment, $participant, $project): void {
        [$process, $state] = learnProcess([
            'action' => 'link_submit',
            'assignment_id' => $assignment->id,
            'user_id' => $participant->id,
            'project_id' => $project->id,
        ]);
    });

    try {
        capacityDeploy($project, $participant);
    } finally {
        $result = $process === null ? null : learnProcessResult($process);
    }

    // Linking inserts a row whose foreign key waits for the project; linking
    // and submitting each lock the enrollment once.
    expect($state)->toBe('waiting')
        ->and($result)->toBe(['attempts' => 2])
        ->and($projectLocks())->toBe(1)
        ->and(AssignmentSubmission::query()->sole()->submitted_at)->not->toBeNull();
});

test('a seat deploying while its participant links a project goes through without waiting', function (): void {
    [$participant, , $project] = capacitySeat($this);
    $assignment = learnAssignment($this->teacher, $this->classroom);
    $process = null;
    $state = null;

    // Linking holds the enrollment; a deployment never locks one.
    afterQuery(['from "classroom_enrollments"', 'for update'], function () use (&$process, &$state, $project, $participant): void {
        [$process, $state] = learnProcess([
            'action' => 'deploy',
            'project_id' => $project->id,
            'user_id' => $participant->id,
        ]);
    });

    try {
        app(LinkAssignmentProjectAction::class)->handle($participant, $assignment, $project->id);
    } finally {
        $result = $process === null ? null : learnProcessResult($process);
    }

    expect($state)->toBe('finished')
        ->and($result)->toBe(['attempts' => 1])
        ->and(Deployment::query()->where('project_id', $project->id)->count())->toBe(1);
});
