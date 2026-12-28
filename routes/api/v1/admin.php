<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\AbuseReportActionController;
use App\Http\Controllers\Api\V1\Admin\AbuseReportController;
use App\Http\Controllers\Api\V1\Admin\AgentController;
use App\Http\Controllers\Api\V1\Admin\AssignmentSnapshotController;
use App\Http\Controllers\Api\V1\Admin\AuditEventController;
use App\Http\Controllers\Api\V1\Admin\ClassroomController;
use App\Http\Controllers\Api\V1\Admin\CustomDomainController;
use App\Http\Controllers\Api\V1\Admin\DeploymentController;
use App\Http\Controllers\Api\V1\Admin\EdgeController;
use App\Http\Controllers\Api\V1\Admin\FeedbackController;
use App\Http\Controllers\Api\V1\Admin\InstitutionDomainController;
use App\Http\Controllers\Api\V1\Admin\InstitutionVerificationController;
use App\Http\Controllers\Api\V1\Admin\LimitProfileController;
use App\Http\Controllers\Api\V1\Admin\OverviewController;
use App\Http\Controllers\Api\V1\Admin\PilotValidationMetricsController;
use App\Http\Controllers\Api\V1\Admin\ProjectControlController;
use App\Http\Controllers\Api\V1\Admin\ProjectController;
use App\Http\Controllers\Api\V1\Admin\UsageSignalsController;
use App\Http\Controllers\Api\V1\Admin\UserController;
use App\Http\Controllers\Api\V1\Admin\WorkspaceController;
use App\Http\Middleware\EnsureAdminHasTwoFactor;
use App\Http\Middleware\EnsureRuntimeFeatureEnabled;
use App\Support\Runtime\RuntimeFeatures;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin Routes
|--------------------------------------------------------------------------
|
| Every route here is for Sakala admins only. `can:admin` answers 403 to any
| other signed-in user before a controller runs; the console hiding its admin
| menu is not the boundary. EnsureAdminHasTwoFactor answers an admin who still
| has to enrol in two-factor authentication first, with a code of its own.
|
*/
Route::prefix('admin')->middleware(['auth:web', EnsureAdminHasTwoFactor::class, 'can:admin'])->group(function (): void {

    // Dashboard
    Route::get('overview', OverviewController::class);

    // Projects, with the stop, suspend, unsuspend, and reconcile controls
    Route::get('projects', [ProjectController::class, 'index']);
    Route::get('projects/{project}', [ProjectController::class, 'show'])->whereUuid('project');
    Route::post('projects/{project}/stop', [ProjectControlController::class, 'stop']);
    Route::post('projects/{project}/suspend', [ProjectControlController::class, 'suspend']);
    Route::post('projects/{project}/unsuspend', [ProjectControlController::class, 'unsuspend']);
    Route::post('projects/{project}/reconcile', [ProjectControlController::class, 'reconcile']);

    // Users
    Route::get('users', [UserController::class, 'index']);
    Route::get('users/{user}', [UserController::class, 'show'])->whereNumber('user');
    Route::patch('users/{user}/role', [UserController::class, 'updateRole'])->whereNumber('user');
    Route::patch('users/{user}/team-limit', [UserController::class, 'updateTeamLimit'])->whereNumber('user');
    Route::put('users/{user}/limit-profile', [UserController::class, 'assignLimitProfile'])->whereNumber('user');

    // For an owner who lost the device; works whatever SAKALA_TWO_FACTOR_ENABLED says, like the login challenge.
    Route::post('users/{user}/two-factor/reset', [UserController::class, 'resetTwoFactor'])->whereNumber('user');

    // Workspaces and limit profiles
    Route::get('workspaces', [WorkspaceController::class, 'index']);
    Route::get('workspaces/{workspace}', [WorkspaceController::class, 'show'])->whereUuid('workspace');
    Route::get('workspaces/{workspace}/usage', [WorkspaceController::class, 'usage'])
        ->whereUuid('workspace')
        ->middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::USAGE_METERING);
    Route::get('workspaces/{workspace}/quotas', [WorkspaceController::class, 'quotas'])->whereUuid('workspace');
    Route::put('workspaces/{workspace}/limit-profile', [WorkspaceController::class, 'assignLimitProfile'])->whereUuid('workspace');
    Route::get('limit-profiles', [LimitProfileController::class, 'index']);
    Route::post('limit-profiles', [LimitProfileController::class, 'store']);
    Route::get('limit-profiles/{limitProfile}', [LimitProfileController::class, 'show'])->whereUuid('limitProfile');
    Route::patch('limit-profiles/{limitProfile}', [LimitProfileController::class, 'update'])->whereUuid('limitProfile');
    Route::delete('limit-profiles/{limitProfile}', [LimitProfileController::class, 'destroy'])->whereUuid('limitProfile');

    // Deployments
    Route::get('deployments/failures', [DeploymentController::class, 'failures']);
    Route::get('deployments/failure-summary', [DeploymentController::class, 'failureSummary']);
    Route::get('deployments/{deployment}', [DeploymentController::class, 'show'])->whereUuid('deployment');
    Route::get('deployments/{deployment}/events', [DeploymentController::class, 'events'])->whereUuid('deployment');
    Route::get('deployments/{deployment}/logs', [DeploymentController::class, 'logs'])->whereUuid('deployment');

    // Runtime nodes
    Route::get('agents', [AgentController::class, 'index']);
    Route::post('agents', [AgentController::class, 'store']);
    Route::get('agents/{agent}', [AgentController::class, 'show'])->whereUuid('agent');
    Route::post('agents/{agent}/rotate', [AgentController::class, 'rotate'])->whereUuid('agent');
    Route::post('agents/{agent}/revoke', [AgentController::class, 'revoke'])->whereUuid('agent');
    Route::get('agents/{agent}/commands', [AgentController::class, 'commands'])->whereUuid('agent');
    Route::get('agents/{agent}/commands/{command}', [AgentController::class, 'command'])->whereUuid(['agent', 'command']);

    // Custom domains of every project (ADR-024); 404 while SAKALA_CUSTOM_DOMAINS_ENABLED is off.
    Route::middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::CUSTOM_DOMAINS)->group(function (): void {
        Route::get('custom-domains', [CustomDomainController::class, 'index']);
        Route::post('custom-domains/{domain}/disable', [CustomDomainController::class, 'disable'])->whereUuid('domain');
        Route::post('custom-domains/{domain}/enable', [CustomDomainController::class, 'enable'])->whereUuid('domain');
    });

    // Campus email verification (ADR-025); 404 while SAKALA_CAMPUS_VERIFICATION_ENABLED is off.
    Route::middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::CAMPUS_VERIFICATION)->group(function (): void {
        Route::get('institution-verifications', [InstitutionVerificationController::class, 'index']);
        Route::post('institution-verifications/{verification}/revoke', [InstitutionVerificationController::class, 'revoke'])->whereUuid('verification');
        Route::post('institution-verifications/{verification}/allow-reclaim', [InstitutionVerificationController::class, 'allowReclaim'])->whereUuid('verification');
        Route::get('institution-domains', [InstitutionDomainController::class, 'index']);
        Route::post('institution-domains', [InstitutionDomainController::class, 'store']);
        Route::patch('institution-domains/{institutionDomain}', [InstitutionDomainController::class, 'update'])->whereUuid('institutionDomain');
    });

    // Sakala Learn classes and deadline snapshots (ADR-026, slice A6). Not
    // behind SAKALA_LEARN_ENABLED: classes and their staff outlive the flag,
    // and the last-teacher rule still holds on workspace and account paths
    // while it is off, so admins must still be able to end a class or change
    // its teachers then.
    Route::get('classrooms', [ClassroomController::class, 'index']);
    Route::get('classrooms/{classroom}', [ClassroomController::class, 'show'])->whereUuid('classroom');
    Route::post('classrooms/{classroom}/end', [ClassroomController::class, 'end'])->whereUuid('classroom');
    Route::post('classrooms/{classroom}/reopen', [ClassroomController::class, 'reopen'])->whereUuid('classroom');
    Route::post('classrooms/{classroom}/teachers', [ClassroomController::class, 'appointTeacher'])->whereUuid('classroom');
    Route::post('classrooms/{classroom}/staff/{staff}/revoke', [ClassroomController::class, 'revokeStaff'])
        ->whereUuid(['classroom', 'staff'])
        ->scopeBindings();
    Route::get('assignment-snapshots', [AssignmentSnapshotController::class, 'index']);
    Route::get('assignment-snapshots/totals', [AssignmentSnapshotController::class, 'totals']);

    // Sakala Edge instances and their health
    Route::get('edges', [EdgeController::class, 'index']);

    // Feedback and audit
    Route::get('feedback', [FeedbackController::class, 'index']);
    Route::patch('feedback/{feedback}', [FeedbackController::class, 'update'])->whereUuid('feedback');
    Route::get('audit-events', AuditEventController::class);

    // Metrics Routes
    Route::get('metrics/pilot-validation', PilotValidationMetricsController::class);

    // Abuse reports (docs/ABUSE.md); 404 while SAKALA_ABUSE_REPORTS_ENABLED is off.
    Route::middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::ABUSE_REPORTS)
        ->prefix('abuse-reports')
        ->whereUuid('report')
        ->group(function (): void {
            Route::get('/', [AbuseReportController::class, 'index']);
            Route::post('/', [AbuseReportController::class, 'store']);
            Route::get('{report}', [AbuseReportController::class, 'show']);
            Route::post('{report}/triage', [AbuseReportController::class, 'triage']);
            Route::post('{report}/notes', [AbuseReportController::class, 'addNote']);
            Route::post('{report}/resolve', [AbuseReportController::class, 'resolve']);
            Route::post('{report}/dismiss', [AbuseReportController::class, 'dismiss']);
            Route::post('{report}/duplicate', [AbuseReportController::class, 'duplicate']);

            Route::post('{report}/suspend-project', [AbuseReportActionController::class, 'suspendProject']);
            Route::post('{report}/suspend-owner-projects', [AbuseReportActionController::class, 'suspendOwnerProjects']);
            Route::post('{report}/disable-domain', [AbuseReportActionController::class, 'disableDomain'])
                ->middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::CUSTOM_DOMAINS);
            Route::post('{report}/lock-bucket', [AbuseReportActionController::class, 'lockBucket']);
            Route::post('{report}/lock-valkey', [AbuseReportActionController::class, 'lockValkey']);
            Route::post('{report}/lift-suspension', [AbuseReportActionController::class, 'liftSuspension']);
            Route::post('{report}/uphold-suspension', [AbuseReportActionController::class, 'upholdSuspension']);
        });

    // Usage & Abuse Signals Routes
    Route::get('signals', UsageSignalsController::class);
});
