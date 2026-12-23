<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * Workspace::roleOf() says who someone is; Workspace::authorizedRoleOf() says
 * what they may do now, and refuses a member without the second factor their
 * team requires. A new caller of roleOf() has to be added here with a reason.
 */
const ROLE_ONLY_CALLERS = [
    // The methods themselves.
    'Models/Workspace.php',
    // `viewMembership` and `leave` stay open; so does work asked for earlier.
    'Policies/WorkspacePolicy.php',
    'Policies/ProjectPolicy.php',
    // A push proves itself to GitHub, not to Sakala.
    'Actions/GitHub/CreatePushDeploymentsAction.php',
    // Who is told about a project does not depend on two-factor authentication.
    'Services/Notification/UserNotifier.php',
    // Whether another person qualifies as class staff.
    'Actions/Classroom/AddClassroomStaffAction.php',
    'Actions/Classroom/ChangeClassroomStaffRoleAction.php',
    'Actions/Admin/AppointClassroomTeacherAction.php',
    // Only the owner of a class seat, who is never asked.
    'Actions/Project/MoveProjectToWorkspaceAction.php',
    // After the policy decided: whether to audit it as an admin's, or what to show.
    'Actions/Project/RevealEnvironmentVariableValueAction.php',
    'Actions/Database/RevealDatabaseCredentialsAction.php',
    'Actions/Bucket/RevealBucketCredentialsAction.php',
    'Actions/Valkey/RevealValkeyCredentialsAction.php',
    'Http/Controllers/Api/Token/TokenController.php',
    'Http/Controllers/Api/V1/ApiToken/ApiTokenController.php',
];

test('only the listed files read a role without the two-factor requirement', function (): void {
    $callers = [];

    foreach (Finder::create()->files()->in(dirname(__DIR__, 2).'/app')->name('*.php') as $file) {
        // Private helpers called on $this go through the model anyway.
        if (preg_match('/(?<!\$this)\??->roleOf\(|function roleOf\(User \$user\)/', $file->getContents()) === 1) {
            $callers[] = str_replace('\\', '/', $file->getRelativePathname());
        }
    }

    expect($callers)->toEqualCanonicalizing(ROLE_ONLY_CALLERS);
});
