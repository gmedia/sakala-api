<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Classroom\ClassroomInviteController;
use App\Http\Controllers\Api\V1\PublicAbuse\AbuseReportController;
use App\Http\Controllers\Api\V1\PublicEmail\EmailLinkController;
use App\Http\Controllers\Api\V1\PublicNotification\NotificationUnsubscribeController;
use App\Http\Controllers\Api\V1\PublicProject\ProjectWakeController;
use App\Http\Middleware\EnsureRuntimeFeatureEnabled;
use App\Services\Auth\EmailLinkConfirmation;
use App\Services\Learn\ClassroomRules;
use App\Support\Runtime\RuntimeFeatures;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/*
|--------------------------------------------------------------------------
| Public Routes
|--------------------------------------------------------------------------
|
| Reached without credentials from pages Sakala serves on project domains,
| from mail clients following a signed link in an email, from the Console
| pages such a link leads to, and from the Console's class join page before the visitor signs in (ADR-026).
| Never stateful: no session, no cookie, no CSRF token, whatever the origin.
| Project domains must never be added to SANCTUM_STATEFUL_DOMAINS.
|
*/

Route::prefix('public')
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->group(function (): void {
        Route::post('projects/{slug}/wake', ProjectWakeController::class)
            ->where('slug', '[a-z0-9-]{1,80}')
            ->middleware('throttle:project-wake')
            ->name('api.v1.public.projects.wake');

        // The signed link in alert emails. Its query is signed byte for byte.
        Route::get('notifications/unsubscribe', [NotificationUnsubscribeController::class, 'show'])
            ->middleware('throttle:notification-unsubscribe')
            ->name('api.v1.public.notifications.unsubscribe.show');
        Route::post('notifications/unsubscribe', [NotificationUnsubscribeController::class, 'store'])
            ->middleware(['throttle:notification-unsubscribe', 'signed'])
            ->name('api.v1.public.notifications.unsubscribe');

        // The buttons of the Console pages an email link leads to. Their query is
        // signed for these paths (EmailLinkConfirmation).
        Route::prefix('email')->middleware('throttle:email-link')->group(function (): void {
            Route::post('verify', [EmailLinkController::class, 'verify'])->name(EmailLinkConfirmation::VERIFY_ROUTE);
            Route::post('change', [EmailLinkController::class, 'change'])->name(EmailLinkConfirmation::CHANGE_ROUTE);
        });

        // A class link (ADR-026); 404 while SAKALA_LEARN_ENABLED is off.
        Route::get('classroom-invites/{token}', [ClassroomInviteController::class, 'show'])
            ->where('token', ClassroomRules::JOIN_TOKEN_ROUTE_PATTERN)
            ->middleware([EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::LEARN, 'throttle:classroom-invite'])
            ->name('api.v1.public.classroom-invites.show');

        // The report form of the public site, a plain form post; 404 while
        // SAKALA_ABUSE_REPORTS_ENABLED is off.
        Route::post('abuse-reports', AbuseReportController::class)
            ->middleware([EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::ABUSE_REPORTS, 'throttle:abuse-report'])
            ->name('api.v1.public.abuse-reports.store');
    });
