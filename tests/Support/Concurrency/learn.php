<?php

declare(strict_types=1);

/*
 * One Sakala Learn action in its own PHP process, and so its own PostgreSQL
 * session, for the concurrency suite (ClassroomCapacityLockingTest). It
 * inherits the test's environment, so it reaches the same database.
 *
 * Argument: JSON {"action": "deploy"|"add_staff"|"link_submit", ...}:
 * - deploy: "project_id", "user_id";
 * - add_staff: "classroom_id", "actor_id", "user_id";
 * - link_submit: "assignment_id", "user_id", "project_id".
 *
 * Prints JSON {"attempts": n}: how often the transaction's first row lock
 * ran. More than 1 means PostgreSQL aborted an attempt (a deadlock) and
 * Laravel ran it again.
 */

use App\Actions\Assignment\LinkAssignmentProjectAction;
use App\Actions\Assignment\SubmitAssignmentAction;
use App\Actions\Classroom\AddClassroomStaffAction;
use App\Actions\Deployment\CreateDeploymentAction;
use App\Data\Deployment\CreateDeploymentData;
use App\Enums\ClassroomStaffRole;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\Project;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config(['sakala.learn.enabled' => true, 'broadcasting.default' => 'null']);
Queue::fake();
Notification::fake();

/** @var array<string, mixed> $input */
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

$firstLock = match ($input['action']) {
    'deploy' => 'from "workspaces"',
    'add_staff' => 'from "users"',
    'link_submit' => 'from "classroom_enrollments"',
};
$attempts = 0;

DB::listen(function (QueryExecuted $query) use ($firstLock, &$attempts): void {
    if (str_contains($query->sql, $firstLock) && str_contains($query->sql, ' for ')) {
        $attempts++;
    }
});

// The console exception handler would print a failure and still exit 0.
try {
    $user = User::query()->findOrFail($input['user_id']);

    match ($input['action']) {
        'deploy' => $app->make(CreateDeploymentAction::class)->handle(
            Project::query()->findOrFail($input['project_id']),
            $user,
            new CreateDeploymentData(branch: 'main', commit_sha: str_repeat('c', 40), commit_message: 'feat: dari proses lain'),
        ),
        'add_staff' => $app->make(AddClassroomStaffAction::class)->handle(
            User::query()->findOrFail($input['actor_id']),
            Classroom::query()->findOrFail($input['classroom_id']),
            $user->id,
            ClassroomStaffRole::Mentor,
        ),
        'link_submit' => (function () use ($app, $input, $user): void {
            $assignment = Assignment::query()->findOrFail($input['assignment_id']);
            $app->make(LinkAssignmentProjectAction::class)->handle($user, $assignment, $input['project_id']);
            $app->make(SubmitAssignmentAction::class)->handle($user, $assignment);
        })(),
    };
} catch (Throwable $e) {
    fwrite(STDERR, $e::class.': '.$e->getMessage().PHP_EOL);

    exit(1);
}

echo json_encode(['attempts' => $attempts], JSON_THROW_ON_ERROR);
