<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\ApiToken\ApiTokenController;
use App\Http\Controllers\Api\V1\Bucket\BucketAttachmentController;
use App\Http\Controllers\Api\V1\Bucket\BucketController;
use App\Http\Controllers\Api\V1\Classroom\AssignmentController;
use App\Http\Controllers\Api\V1\Classroom\AssignmentProgressController;
use App\Http\Controllers\Api\V1\Classroom\AssignmentSnapshotController;
use App\Http\Controllers\Api\V1\Classroom\ClassroomController;
use App\Http\Controllers\Api\V1\Classroom\ClassroomInvitationController;
use App\Http\Controllers\Api\V1\Classroom\ClassroomInviteController;
use App\Http\Controllers\Api\V1\Classroom\ClassroomJoinLinkController;
use App\Http\Controllers\Api\V1\Classroom\ClassroomParticipantController;
use App\Http\Controllers\Api\V1\Classroom\ClassroomRosterController;
use App\Http\Controllers\Api\V1\Classroom\ClassroomStaffController;
use App\Http\Controllers\Api\V1\Classroom\ClassroomSurveyController;
use App\Http\Controllers\Api\V1\Classroom\ParticipantAssignmentController;
use App\Http\Controllers\Api\V1\CustomDomain\ProjectDomainController;
use App\Http\Controllers\Api\V1\Database\DatabaseAttachmentController;
use App\Http\Controllers\Api\V1\Database\DatabaseController;
use App\Http\Controllers\Api\V1\Database\DatabaseExportController;
use App\Http\Controllers\Api\V1\Deployment\DeploymentController;
use App\Http\Controllers\Api\V1\Feedback\FeedbackController;
use App\Http\Controllers\Api\V1\GitHub\GithubInstallationController;
use App\Http\Controllers\Api\V1\GitHub\GithubRepositoryController;
use App\Http\Controllers\Api\V1\Notification\NotificationController;
use App\Http\Controllers\Api\V1\Notification\NotificationPreferenceController;
use App\Http\Controllers\Api\V1\Profile\ProfileController;
use App\Http\Controllers\Api\V1\Project\DomainPreviewController;
use App\Http\Controllers\Api\V1\Project\EnvironmentVariableController;
use App\Http\Controllers\Api\V1\Project\ProjectController;
use App\Http\Controllers\Api\V1\Project\ProjectMetricsController;
use App\Http\Controllers\Api\V1\Project\ProjectMoveController;
use App\Http\Controllers\Api\V1\Project\ProjectProcessController;
use App\Http\Controllers\Api\V1\Project\ProjectRuntimeLogController;
use App\Http\Controllers\Api\V1\Project\SkippedPushController;
use App\Http\Controllers\Api\V1\Project\SuspensionAppealController;
use App\Http\Controllers\Api\V1\Runtime\PilotLimitsController;
use App\Http\Controllers\Api\V1\Runtime\RegionController;
use App\Http\Controllers\Api\V1\Schedule\ProjectScheduleController;
use App\Http\Controllers\Api\V1\Schedule\ScheduleRunController;
use App\Http\Controllers\Api\V1\Uptime\ProjectUptimeController;
use App\Http\Controllers\Api\V1\Usage\ProjectUsageController;
use App\Http\Controllers\Api\V1\Usage\WorkspaceUsageController;
use App\Http\Controllers\Api\V1\Valkey\ValkeyAttachmentController;
use App\Http\Controllers\Api\V1\Valkey\ValkeyController;
use App\Http\Controllers\Api\V1\Workspace\WorkspaceController;
use App\Http\Controllers\Api\V1\Workspace\WorkspaceInvitationController;
use App\Http\Controllers\Api\V1\Workspace\WorkspaceMemberController;
use App\Http\Controllers\Api\V1\Workspace\WorkspaceQuotaController;
use App\Http\Middleware\EnsureDatabaseExportsEnabled;
use App\Http\Middleware\EnsureEmailDeliveryAvailable;
use App\Http\Middleware\EnsureLegalAcceptance;
use App\Http\Middleware\EnsureRuntimeFeatureEnabled;
use App\Services\Learn\ClassroomRules;
use App\Support\Runtime\RuntimeFeatures;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Sakala Console App Routes
|--------------------------------------------------------------------------
*/

Route::prefix('app')->middleware('auth:web')->group(function (): void {
    // Feedback routes
    Route::post('/feedback', [FeedbackController::class, 'store'])
        ->middleware('throttle:feedback')
        ->name('api.v1.app.feedback.store');

    // Pilot runtime and quota limits
    Route::get('/pilot-limits', [PilotLimitsController::class, 'show'])
        ->name('api.v1.app.pilot-limits.show');

    // Regions a project may run in
    Route::get('/regions', [RegionController::class, 'index'])
        ->name('api.v1.app.regions.index');

    // Project routes
    Route::get('projects/domain-preview', DomainPreviewController::class)
        ->name('api.v1.app.projects.domain-preview');
    Route::apiResource('projects', ProjectController::class)
        ->only(['index', 'store', 'show', 'update', 'destroy'])
        ->middlewareFor('store', EnsureLegalAcceptance::class);
    Route::post('projects/{project}/inspection', [ProjectController::class, 'inspect'])
        ->middleware(['throttle:inspection', EnsureLegalAcceptance::class])
        ->name('api.v1.app.projects.inspection');
    Route::post('projects/{project}/wake', [ProjectController::class, 'wake'])
        ->name('api.v1.app.projects.wake');
    Route::post('projects/{project}/restart', [ProjectController::class, 'restart'])
        ->middleware(EnsureLegalAcceptance::class)
        ->name('api.v1.app.projects.restart');
    Route::get('projects/{project}/metrics', ProjectMetricsController::class)
        ->name('api.v1.app.projects.metrics');
    Route::get('projects/{project}/skipped-pushes', SkippedPushController::class)
        ->name('api.v1.app.projects.skipped-pushes.index');
    // Appeals against a suspension (docs/ABUSE.md); 404 while SAKALA_ABUSE_REPORTS_ENABLED is off.
    Route::middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::ABUSE_REPORTS)->group(function (): void {
        Route::get('projects/{project}/appeals', [SuspensionAppealController::class, 'index'])
            ->name('api.v1.app.projects.appeals.index');
        Route::post('projects/{project}/appeals', [SuspensionAppealController::class, 'store'])
            ->middleware('throttle:suspension-appeal')
            ->name('api.v1.app.projects.appeals.store');
    });
    // Out of a class seat into the participant's personal workspace (ADR-026).
    // Not behind SAKALA_LEARN_ENABLED: classrooms:sweep deletes seats whether
    // or not the feature is on, so the way out must stay open too.
    Route::post('projects/{project}/move-to-personal', ProjectMoveController::class)
        ->name('api.v1.app.projects.move-to-personal');

    // Runtime log search; 404 while SAKALA_RUNTIME_LOG_SEARCH_ENABLED is off.
    Route::get('projects/{project}/runtime-logs', ProjectRuntimeLogController::class)
        ->middleware([EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::RUNTIME_LOG_SEARCH, 'throttle:log-search'])
        ->name('api.v1.app.projects.runtime-logs.index');

    // Uptime of a project's app; 404 while SAKALA_UPTIME_ALERTS_ENABLED is off.
    Route::get('projects/{project}/uptime', ProjectUptimeController::class)
        ->middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::UPTIME)
        ->name('api.v1.app.projects.uptime.show');

    // Metered usage of a project; 404 while SAKALA_USAGE_METERING_ENABLED is off.
    Route::get('projects/{project}/usage', ProjectUsageController::class)
        ->middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::USAGE_METERING)
        ->name('api.v1.app.projects.usage.show');

    // Environment variable routes
    Route::scopeBindings()->group(function (): void {
        Route::get(
            'projects/{project}/environment-variables',
            [EnvironmentVariableController::class, 'index']
        )->name('api.v1.app.projects.environment-variables.index');

        Route::post(
            'projects/{project}/environment-variables',
            [EnvironmentVariableController::class, 'store']
        )->name('api.v1.app.projects.environment-variables.store');

        Route::patch(
            'projects/{project}/environment-variables/{environmentVariable}',
            [EnvironmentVariableController::class, 'update']
        )->name('api.v1.app.projects.environment-variables.update');

        Route::delete(
            'projects/{project}/environment-variables/{environmentVariable}',
            [EnvironmentVariableController::class, 'destroy']
        )->name('api.v1.app.projects.environment-variables.destroy');

        Route::get(
            'projects/{project}/environment-variables/{environmentVariable}/value',
            [EnvironmentVariableController::class, 'value']
        )->name('api.v1.app.projects.environment-variables.value');
    });

    // Worker processes of a project (ADR-022); 404 while SAKALA_WORKERS_ENABLED is off.
    Route::scopeBindings()
        ->middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::WORKERS)
        ->whereUuid(['process'])
        ->group(function (): void {
            Route::get('projects/{project}/processes', [ProjectProcessController::class, 'index'])
                ->name('api.v1.app.projects.processes.index');
            Route::post('projects/{project}/processes', [ProjectProcessController::class, 'store'])
                ->name('api.v1.app.projects.processes.store');
            Route::patch('projects/{project}/processes/{process}', [ProjectProcessController::class, 'update'])
                ->name('api.v1.app.projects.processes.update');
            Route::delete('projects/{project}/processes/{process}', [ProjectProcessController::class, 'destroy'])
                ->name('api.v1.app.projects.processes.destroy');
        });

    // Schedules of a project and their runs (ADR-022); 404 while
    // SAKALA_SCHEDULES_ENABLED is off. Run now starts work like a deployment,
    // so it needs the current legal terms.
    Route::scopeBindings()
        ->middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::SCHEDULES)
        ->whereUuid(['schedule', 'run'])
        ->group(function (): void {
            Route::get('projects/{project}/schedules', [ProjectScheduleController::class, 'index'])
                ->name('api.v1.app.projects.schedules.index');
            Route::post('projects/{project}/schedules', [ProjectScheduleController::class, 'store'])
                ->name('api.v1.app.projects.schedules.store');
            Route::get('projects/{project}/schedules/{schedule}', [ProjectScheduleController::class, 'show'])
                ->name('api.v1.app.projects.schedules.show');
            Route::patch('projects/{project}/schedules/{schedule}', [ProjectScheduleController::class, 'update'])
                ->name('api.v1.app.projects.schedules.update');
            Route::delete('projects/{project}/schedules/{schedule}', [ProjectScheduleController::class, 'destroy'])
                ->name('api.v1.app.projects.schedules.destroy');
            Route::get('projects/{project}/schedules/{schedule}/runs', [ScheduleRunController::class, 'index'])
                ->name('api.v1.app.projects.schedules.runs.index');
            Route::post('projects/{project}/schedules/{schedule}/runs', [ScheduleRunController::class, 'store'])
                ->middleware(EnsureLegalAcceptance::class)
                ->name('api.v1.app.projects.schedules.runs.store');
            Route::post('projects/{project}/schedules/{schedule}/runs/{run}/cancel', [ScheduleRunController::class, 'cancel'])
                ->name('api.v1.app.projects.schedules.runs.cancel');
            Route::get('projects/{project}/schedules/{schedule}/runs/{run}/logs', [ScheduleRunController::class, 'logs'])
                ->name('api.v1.app.projects.schedules.runs.logs');
        });

    // Custom domains of a project (ADR-024); 404 while
    // SAKALA_CUSTOM_DOMAINS_ENABLED is off. "Check now" asks the domain's
    // name servers, so it is rate limited per domain and per user.
    Route::scopeBindings()
        ->middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::CUSTOM_DOMAINS)
        ->whereUuid(['project', 'domain'])
        ->group(function (): void {
            Route::get('projects/{project}/domains', [ProjectDomainController::class, 'index'])
                ->name('api.v1.app.projects.domains.index');
            Route::post('projects/{project}/domains', [ProjectDomainController::class, 'store'])
                ->name('api.v1.app.projects.domains.store');
            Route::post('projects/{project}/domains/{domain}/check', [ProjectDomainController::class, 'check'])
                ->middleware('throttle:custom-domain-check')
                ->name('api.v1.app.projects.domains.check');
            Route::delete('projects/{project}/domains/{domain}', [ProjectDomainController::class, 'destroy'])
                ->name('api.v1.app.projects.domains.destroy');
        });

    // GitHub routes
    Route::prefix('github')->group(function (): void {
        Route::get('/installations', [GithubInstallationController::class, 'index'])->name('api.v1.app.github.installations.index');
        Route::get('/installations/{installation}/repositories', [GithubInstallationController::class, 'repositories'])->name('api.v1.app.github.installations.repositories.index');
        Route::get('/installations/{installation}/repositories/{repositoryId}/branches', [GithubInstallationController::class, 'branches'])->whereNumber('repositoryId')->name('api.v1.app.github.installations.repositories.branches.index');
        Route::post('/repositories/validate', [GithubRepositoryController::class, 'validate'])
            ->name('api.v1.app.github.repositories.validate');
        Route::get('/repositories/branches', [GithubRepositoryController::class, 'branches'])
            ->name('api.v1.app.github.repositories.branches');
    });

    // Deployment routes
    Route::scopeBindings()->group(function (): void {
        Route::apiResource('projects.deployments', DeploymentController::class)
            ->only(['store', 'show', 'index'])
            ->middlewareFor('store', EnsureLegalAcceptance::class);

        Route::prefix('projects/{project}/deployments/{deployment}')
            ->group(function (): void {
                Route::get('/events', [DeploymentController::class, 'events']);
                Route::get('/logs', [DeploymentController::class, 'logs']);
                Route::post('/cancel', [DeploymentController::class, 'cancel'])
                    ->name('api.v1.app.projects.deployments.cancel');
                Route::post('/rollback', [DeploymentController::class, 'rollback'])
                    ->middleware(EnsureLegalAcceptance::class)
                    ->name('api.v1.app.projects.deployments.rollback');
            });
    });

    // Notification routes
    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('api.v1.app.notifications.index');
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])
        ->name('api.v1.app.notifications.unread-count');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])
        ->name('api.v1.app.notifications.read-all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])
        ->whereUuid('notification')
        ->name('api.v1.app.notifications.read');
    Route::get('/notification-preferences', [NotificationPreferenceController::class, 'show'])
        ->name('api.v1.app.notification-preferences.show');
    Route::patch('/notification-preferences', [NotificationPreferenceController::class, 'update'])
        ->name('api.v1.app.notification-preferences.update');

    // Personal access tokens of the signed-in account (api #130); 404 while
    // SAKALA_API_TOKENS_ENABLED is off. Session only, like every route here:
    // a token can never manage tokens. Creating and regenerating are rate
    // limited per account (`api-token-create`).
    Route::middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::API_TOKENS)
        // At most 18 digits, so the ID always fits the controller's int.
        ->where(['apiToken' => '[0-9]{1,18}'])
        ->group(function (): void {
            Route::get('/api-tokens', [ApiTokenController::class, 'index'])
                ->name('api.v1.app.api-tokens.index');
            Route::post('/api-tokens', [ApiTokenController::class, 'store'])
                ->middleware('throttle:api-token-create')
                ->name('api.v1.app.api-tokens.store');
            Route::delete('/api-tokens', [ApiTokenController::class, 'destroyAll'])
                ->name('api.v1.app.api-tokens.destroy-all');
            Route::post('/api-tokens/{apiToken}/regenerate', [ApiTokenController::class, 'regenerate'])
                ->middleware('throttle:api-token-create')
                ->name('api.v1.app.api-tokens.regenerate');
            Route::delete('/api-tokens/{apiToken}', [ApiTokenController::class, 'destroy'])
                ->name('api.v1.app.api-tokens.destroy');
        });

    // Workspace routes
    Route::get('/workspaces', [WorkspaceController::class, 'index'])
        ->name('api.v1.app.workspaces.index');
    Route::post('/workspaces', [WorkspaceController::class, 'store'])
        ->name('api.v1.app.workspaces.store');
    Route::get('/workspaces/{workspace}', [WorkspaceController::class, 'show'])
        ->whereUuid('workspace')
        ->name('api.v1.app.workspaces.show');
    Route::patch('/workspaces/{workspace}', [WorkspaceController::class, 'update'])
        ->whereUuid('workspace')
        ->name('api.v1.app.workspaces.update');
    Route::delete('/workspaces/{workspace}', [WorkspaceController::class, 'destroy'])
        ->whereUuid('workspace')
        ->name('api.v1.app.workspaces.destroy');
    Route::post('/workspaces/{workspace}/leave', [WorkspaceController::class, 'leave'])
        ->whereUuid('workspace')
        ->name('api.v1.app.workspaces.leave');
    // Current use against each limit, and what metering counted; the latter is
    // 404 while SAKALA_USAGE_METERING_ENABLED is off.
    Route::get('/workspaces/{workspace}/quotas', WorkspaceQuotaController::class)
        ->whereUuid('workspace')
        ->name('api.v1.app.workspaces.quotas.show');
    Route::get('/workspaces/{workspace}/usage', WorkspaceUsageController::class)
        ->whereUuid('workspace')
        ->middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::USAGE_METERING)
        ->name('api.v1.app.workspaces.usage.show');

    Route::scopeBindings()->whereUuid(['workspace', 'member', 'invitation'])->group(function (): void {
        Route::get('/workspaces/{workspace}/members', [WorkspaceMemberController::class, 'index'])
            ->name('api.v1.app.workspaces.members.index');
        Route::patch('/workspaces/{workspace}/members/{member}', [WorkspaceMemberController::class, 'update'])
            ->name('api.v1.app.workspaces.members.update');
        Route::delete('/workspaces/{workspace}/members/{member}', [WorkspaceMemberController::class, 'destroy'])
            ->name('api.v1.app.workspaces.members.destroy');

        Route::get('/workspaces/{workspace}/invitations', [WorkspaceInvitationController::class, 'index'])
            ->name('api.v1.app.workspaces.invitations.index');
        Route::post('/workspaces/{workspace}/invitations', [WorkspaceInvitationController::class, 'store'])
            ->middleware([EnsureEmailDeliveryAvailable::class, 'throttle:workspace-invitations'])
            ->name('api.v1.app.workspaces.invitations.store');
        Route::delete('/workspaces/{workspace}/invitations/{invitation}', [WorkspaceInvitationController::class, 'destroy'])
            ->name('api.v1.app.workspaces.invitations.destroy');
    });

    // Managed databases of a workspace (ADR-020). Creating one starts using the
    // service, so it needs the current legal terms like a project.
    Route::scopeBindings()->whereUuid(['workspace', 'database'])->group(function (): void {
        Route::get('/workspaces/{workspace}/databases', [DatabaseController::class, 'index'])
            ->name('api.v1.app.workspaces.databases.index');
        Route::post('/workspaces/{workspace}/databases', [DatabaseController::class, 'store'])
            ->middleware(EnsureLegalAcceptance::class)
            ->name('api.v1.app.workspaces.databases.store');
        Route::get('/workspaces/{workspace}/databases/{database}', [DatabaseController::class, 'show'])
            ->name('api.v1.app.workspaces.databases.show');
        Route::patch('/workspaces/{workspace}/databases/{database}', [DatabaseController::class, 'update'])
            ->name('api.v1.app.workspaces.databases.update');
        Route::delete('/workspaces/{workspace}/databases/{database}', [DatabaseController::class, 'destroy'])
            ->name('api.v1.app.workspaces.databases.destroy');
        Route::get('/workspaces/{workspace}/databases/{database}/credentials', [DatabaseController::class, 'credentials'])
            ->name('api.v1.app.workspaces.databases.credentials');
        Route::post('/workspaces/{workspace}/databases/{database}/rotate-password', [DatabaseController::class, 'rotatePassword'])
            ->name('api.v1.app.workspaces.databases.rotate-password');
        Route::post('/workspaces/{workspace}/databases/{database}/extensions', [DatabaseController::class, 'installExtension'])
            ->name('api.v1.app.workspaces.databases.extensions.store');
    });

    // "Unduh isi database" (docs/DATABASE.md): the endpoints answer 404 while
    // it is off or the workspace is outside the pilot, except deleting.
    Route::scopeBindings()->whereUuid(['workspace', 'database', 'export'])->group(function (): void {
        Route::middleware(EnsureDatabaseExportsEnabled::class)->group(function (): void {
            Route::get('/workspaces/{workspace}/databases/{database}/exports', [DatabaseExportController::class, 'show'])
                ->name('api.v1.app.workspaces.databases.exports.show');
            Route::post('/workspaces/{workspace}/databases/{database}/exports', [DatabaseExportController::class, 'store'])
                ->middleware('throttle:database-export')
                ->name('api.v1.app.workspaces.databases.exports.store');
            Route::post('/workspaces/{workspace}/databases/{database}/exports/{export}/link', [DatabaseExportController::class, 'link'])
                ->middleware('throttle:database-export-link')
                ->name('api.v1.app.workspaces.databases.exports.link');
        });
        Route::delete('/workspaces/{workspace}/databases/{database}/exports/{export}', [DatabaseExportController::class, 'destroy'])
            ->name('api.v1.app.workspaces.databases.exports.destroy');
    });

    // The project is not a child of the database before it is attached, so
    // the controller checks that both belong to the workspace.
    Route::whereUuid(['workspace', 'database', 'project'])->group(function (): void {
        Route::post('/workspaces/{workspace}/databases/{database}/attachments/{project}', [DatabaseAttachmentController::class, 'store'])
            ->name('api.v1.app.workspaces.databases.attachments.store');
        Route::delete('/workspaces/{workspace}/databases/{database}/attachments/{project}', [DatabaseAttachmentController::class, 'destroy'])
            ->name('api.v1.app.workspaces.databases.attachments.destroy');
    });

    // Managed S3 buckets of a workspace (ADR-021). Creating one starts using
    // the service, so it needs the current legal terms like a project.
    Route::scopeBindings()->whereUuid(['workspace', 'bucket'])->group(function (): void {
        Route::get('/workspaces/{workspace}/buckets', [BucketController::class, 'index'])
            ->name('api.v1.app.workspaces.buckets.index');
        Route::post('/workspaces/{workspace}/buckets', [BucketController::class, 'store'])
            ->middleware(EnsureLegalAcceptance::class)
            ->name('api.v1.app.workspaces.buckets.store');
        Route::get('/workspaces/{workspace}/buckets/{bucket}', [BucketController::class, 'show'])
            ->name('api.v1.app.workspaces.buckets.show');
        Route::patch('/workspaces/{workspace}/buckets/{bucket}', [BucketController::class, 'update'])
            ->name('api.v1.app.workspaces.buckets.update');
        Route::delete('/workspaces/{workspace}/buckets/{bucket}', [BucketController::class, 'destroy'])
            ->name('api.v1.app.workspaces.buckets.destroy');
        Route::get('/workspaces/{workspace}/buckets/{bucket}/credentials', [BucketController::class, 'credentials'])
            ->name('api.v1.app.workspaces.buckets.credentials');
        Route::post('/workspaces/{workspace}/buckets/{bucket}/rotate-key', [BucketController::class, 'rotateKey'])
            ->name('api.v1.app.workspaces.buckets.rotate-key');
    });

    // The project is not a child of the bucket before it is attached, so the
    // controller checks that both belong to the workspace.
    Route::whereUuid(['workspace', 'bucket', 'project'])->group(function (): void {
        Route::post('/workspaces/{workspace}/buckets/{bucket}/attachments/{project}', [BucketAttachmentController::class, 'store'])
            ->name('api.v1.app.workspaces.buckets.attachments.store');
        Route::delete('/workspaces/{workspace}/buckets/{bucket}/attachments/{project}', [BucketAttachmentController::class, 'destroy'])
            ->name('api.v1.app.workspaces.buckets.attachments.destroy');
    });

    // Managed Valkey stores of a workspace (ADR-023); 404 while
    // SAKALA_VALKEY_ENABLED is off. Creating one starts using a resource, so
    // it needs the current legal terms like a bucket. The project is not a
    // child of the store before it is attached, so the attachment controller
    // checks that both belong to the workspace.
    Route::middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::VALKEY)->group(function (): void {
        Route::scopeBindings()->whereUuid(['workspace', 'valkey'])->group(function (): void {
            Route::get('/workspaces/{workspace}/valkeys', [ValkeyController::class, 'index'])
                ->name('api.v1.app.workspaces.valkeys.index');
            Route::post('/workspaces/{workspace}/valkeys', [ValkeyController::class, 'store'])
                ->middleware(EnsureLegalAcceptance::class)
                ->name('api.v1.app.workspaces.valkeys.store');
            Route::get('/workspaces/{workspace}/valkeys/{valkey}', [ValkeyController::class, 'show'])
                ->name('api.v1.app.workspaces.valkeys.show');
            Route::patch('/workspaces/{workspace}/valkeys/{valkey}', [ValkeyController::class, 'update'])
                ->name('api.v1.app.workspaces.valkeys.update');
            Route::delete('/workspaces/{workspace}/valkeys/{valkey}', [ValkeyController::class, 'destroy'])
                ->name('api.v1.app.workspaces.valkeys.destroy');
            Route::get('/workspaces/{workspace}/valkeys/{valkey}/credentials', [ValkeyController::class, 'credentials'])
                ->name('api.v1.app.workspaces.valkeys.credentials');
            Route::post('/workspaces/{workspace}/valkeys/{valkey}/rotate-password', [ValkeyController::class, 'rotatePassword'])
                ->name('api.v1.app.workspaces.valkeys.rotate-password');
        });

        Route::whereUuid(['workspace', 'valkey', 'project'])->group(function (): void {
            Route::post('/workspaces/{workspace}/valkeys/{valkey}/attachments/{project}', [ValkeyAttachmentController::class, 'store'])
                ->name('api.v1.app.workspaces.valkeys.attachments.store');
            Route::delete('/workspaces/{workspace}/valkeys/{valkey}/attachments/{project}', [ValkeyAttachmentController::class, 'destroy'])
                ->name('api.v1.app.workspaces.valkeys.attachments.destroy');
        });
    });

    // Sakala Learn (ADR-026); 404 while SAKALA_LEARN_ENABLED is off. Joining
    // through a class link or an invitation is open to any signed-in account,
    // rate limited per account; everything else checks class staff in
    // ClassroomPolicy.
    Route::middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::LEARN)->group(function (): void {
        Route::whereUuid(['workspace'])->group(function (): void {
            Route::get('/workspaces/{workspace}/classrooms', [ClassroomController::class, 'index'])
                ->name('api.v1.app.workspaces.classrooms.index');
            Route::post('/workspaces/{workspace}/classrooms', [ClassroomController::class, 'store'])
                ->name('api.v1.app.workspaces.classrooms.store');
        });

        Route::whereUuid(['classroom'])->group(function (): void {
            Route::get('/classrooms/{classroom}', [ClassroomController::class, 'show'])
                ->name('api.v1.app.classrooms.show');
            Route::patch('/classrooms/{classroom}', [ClassroomController::class, 'update'])
                ->name('api.v1.app.classrooms.update');
            Route::delete('/classrooms/{classroom}', [ClassroomController::class, 'destroy'])
                ->name('api.v1.app.classrooms.destroy');
            Route::get('/classrooms/{classroom}/join-link', [ClassroomJoinLinkController::class, 'show'])
                ->name('api.v1.app.classrooms.join-link.show');
            Route::post('/classrooms/{classroom}/join-link', [ClassroomJoinLinkController::class, 'store'])
                ->name('api.v1.app.classrooms.join-link.store');
            Route::delete('/classrooms/{classroom}/join-link', [ClassroomJoinLinkController::class, 'destroy'])
                ->name('api.v1.app.classrooms.join-link.destroy');

            Route::get('/classrooms/{classroom}/participants', [ClassroomParticipantController::class, 'index'])
                ->name('api.v1.app.classrooms.participants.index');

            // End now (slice A5); a later `ends_at` (PATCH) brings it back.
            Route::post('/classrooms/{classroom}/end', [ClassroomController::class, 'end'])
                ->name('api.v1.app.classrooms.end');

            // A CSV roster: checked, then invited by email (multipart upload).
            Route::post('/classrooms/{classroom}/roster/preview', [ClassroomRosterController::class, 'preview'])
                ->middleware('throttle:classroom-roster')
                ->name('api.v1.app.classrooms.roster.preview');
            Route::post('/classrooms/{classroom}/roster/import', [ClassroomRosterController::class, 'import'])
                ->middleware([EnsureEmailDeliveryAvailable::class, 'throttle:classroom-roster'])
                ->name('api.v1.app.classrooms.roster.import');

            Route::get('/classrooms/{classroom}/staff', [ClassroomStaffController::class, 'index'])
                ->name('api.v1.app.classrooms.staff.index');
            Route::post('/classrooms/{classroom}/staff', [ClassroomStaffController::class, 'store'])
                ->name('api.v1.app.classrooms.staff.store');

            // {staff} and {invitation} are found through the class (scoped
            // bindings), so an ID of another class is a 404; {invitation}
            // only matches rows not yet accepted (Classroom::invitations()).
            Route::scopeBindings()->whereUuid(['staff', 'invitation', 'enrollment'])->group(function (): void {
                Route::patch('/classrooms/{classroom}/staff/{staff}', [ClassroomStaffController::class, 'update'])
                    ->name('api.v1.app.classrooms.staff.update');
                Route::delete('/classrooms/{classroom}/staff/{staff}', [ClassroomStaffController::class, 'destroy'])
                    ->name('api.v1.app.classrooms.staff.destroy');

                Route::post('/classrooms/{classroom}/invitations/{invitation}/resend', [ClassroomInvitationController::class, 'resend'])
                    ->middleware([EnsureEmailDeliveryAvailable::class, 'throttle:classroom-roster'])
                    ->name('api.v1.app.classrooms.invitations.resend');
                Route::delete('/classrooms/{classroom}/invitations/{invitation}', [ClassroomInvitationController::class, 'destroy'])
                    ->middleware('throttle:classroom-roster')
                    ->name('api.v1.app.classrooms.invitations.destroy');

                // Remove a participant (slice A5); {enrollment} goes through
                // Classroom::enrollments(), and only an active one is removed.
                Route::delete('/classrooms/{classroom}/participants/{enrollment}', [ClassroomParticipantController::class, 'destroy'])
                    ->middleware('throttle:classroom-roster')
                    ->name('api.v1.app.classrooms.participants.destroy');
            });
        });

        // Assignments (slice A3). Teachers manage them; teachers and mentors
        // read every participant's progress and check again; a participant
        // reads the list with their own progress, links a project from their
        // own seat, and submits. Participant endpoints never take another
        // participant's ID: the enrollment is the caller's own.
        Route::whereUuid(['classroom'])->group(function (): void {
            Route::get('/classrooms/{classroom}/assignments', [AssignmentController::class, 'index'])
                ->name('api.v1.app.classrooms.assignments.index');
            Route::post('/classrooms/{classroom}/assignments', [AssignmentController::class, 'store'])
                ->name('api.v1.app.classrooms.assignments.store');
            Route::put('/classrooms/{classroom}/assignments/order', [AssignmentController::class, 'reorder'])
                ->name('api.v1.app.classrooms.assignments.order');
            Route::get('/classrooms/{classroom}/me/assignments', [ParticipantAssignmentController::class, 'index'])
                ->name('api.v1.app.classrooms.me.assignments.index');

            // Pilot metrics (slice A6): deadline snapshots for staff, counts
            // only; the end-of-class survey for teachers.
            Route::get('/classrooms/{classroom}/assignment-snapshots', [AssignmentSnapshotController::class, 'index'])
                ->name('api.v1.app.classrooms.assignment-snapshots.index');
            Route::get('/classrooms/{classroom}/survey', [ClassroomSurveyController::class, 'show'])
                ->name('api.v1.app.classrooms.survey.show');
            Route::put('/classrooms/{classroom}/survey', [ClassroomSurveyController::class, 'update'])
                ->name('api.v1.app.classrooms.survey.update');
        });

        Route::whereUuid(['assignment', 'enrollment'])->group(function (): void {
            Route::get('/assignments/{assignment}', [AssignmentController::class, 'show'])
                ->name('api.v1.app.assignments.show');
            Route::patch('/assignments/{assignment}', [AssignmentController::class, 'update'])
                ->name('api.v1.app.assignments.update');
            Route::delete('/assignments/{assignment}', [AssignmentController::class, 'destroy'])
                ->name('api.v1.app.assignments.destroy');

            Route::get('/assignments/{assignment}/summary', [AssignmentProgressController::class, 'summary'])
                ->name('api.v1.app.assignments.summary');
            Route::get('/assignments/{assignment}/participants', [AssignmentProgressController::class, 'participants'])
                ->name('api.v1.app.assignments.participants.index');
            Route::get('/assignments/{assignment}/participants/{enrollment}', [AssignmentProgressController::class, 'participant'])
                ->name('api.v1.app.assignments.participants.show');
            Route::get('/assignments/{assignment}/participants/{enrollment}/checks', [AssignmentProgressController::class, 'participantChecks'])
                ->name('api.v1.app.assignments.participants.checks');
            Route::post('/assignments/{assignment}/checks', [AssignmentProgressController::class, 'check'])
                ->name('api.v1.app.assignments.checks.store');

            Route::put('/assignments/{assignment}/project', [ParticipantAssignmentController::class, 'link'])
                ->name('api.v1.app.assignments.project.update');
            Route::get('/assignments/{assignment}/submission', [ParticipantAssignmentController::class, 'show'])
                ->name('api.v1.app.assignments.submission.show');
            Route::post('/assignments/{assignment}/submission', [ParticipantAssignmentController::class, 'submit'])
                ->name('api.v1.app.assignments.submission.store');
            Route::get('/assignments/{assignment}/submission/checks', [ParticipantAssignmentController::class, 'checks'])
                ->name('api.v1.app.assignments.submission.checks');
        });

        // Reading a link is public (routes/api/v1/public.php); joining needs a session.
        Route::post('/classroom-invites/{token}/accept', [ClassroomInviteController::class, 'accept'])
            ->where('token', ClassroomRules::JOIN_TOKEN_ROUTE_PATTERN)
            ->middleware('throttle:classroom-join')
            ->name('api.v1.app.classroom-invites.accept');
    });

    // Invitations addressed to the caller
    Route::get('/workspace-invitations', [WorkspaceInvitationController::class, 'mine'])
        ->name('api.v1.app.workspace-invitations.index');
    Route::get('/workspace-invitations/{invitation}', [WorkspaceInvitationController::class, 'show'])
        ->whereUuid('invitation')
        ->middleware('throttle:account-security')
        ->name('api.v1.app.workspace-invitations.show');
    Route::post('/workspace-invitations/{invitation}/accept', [WorkspaceInvitationController::class, 'accept'])
        ->whereUuid('invitation')
        ->middleware('throttle:account-security')
        ->name('api.v1.app.workspace-invitations.accept');
    Route::post('/workspace-invitations/{invitation}/decline', [WorkspaceInvitationController::class, 'decline'])
        ->whereUuid('invitation')
        ->middleware('throttle:account-security')
        ->name('api.v1.app.workspace-invitations.decline');

    // Profile routes
    Route::patch('/profile', [ProfileController::class, 'update'])
        ->name('api.v1.app.profile.update');
    Route::delete('/profile/avatar', [ProfileController::class, 'destroyAvatar'])
        ->name('api.v1.app.profile.avatar.destroy');
});
