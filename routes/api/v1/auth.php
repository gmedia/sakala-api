<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Auth\AccountController;
use App\Http\Controllers\Api\V1\Auth\AuthOptionsController;
use App\Http\Controllers\Api\V1\Auth\ConfirmIdentityController;
use App\Http\Controllers\Api\V1\Auth\CurrentUserController;
use App\Http\Controllers\Api\V1\Auth\EmailChangeController;
use App\Http\Controllers\Api\V1\Auth\InstitutionVerificationController;
use App\Http\Controllers\Api\V1\Auth\LegalAcceptanceController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\LogoutController;
use App\Http\Controllers\Api\V1\Auth\PasswordController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\ResendVerificationNotificationController;
use App\Http\Controllers\Api\V1\Auth\TwoFactorChallengeController;
use App\Http\Controllers\Api\V1\Auth\TwoFactorController;
use App\Http\Middleware\EnsureEmailDeliveryAvailable;
use App\Http\Middleware\EnsureRuntimeFeatureEnabled;
use App\Http\Middleware\EnsureTwoFactorManageable;
use App\Http\Middleware\LogOutPendingTwoFactorLogin;
use App\Support\Runtime\RuntimeFeatures;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Auth Routes (Sanctum SPA & OAuth)
|--------------------------------------------------------------------------
*/
Route::prefix('auth')->group(function (): void {
    Route::get('options', AuthOptionsController::class)->name('api.v1.auth.options');

    Route::post('register', RegisterController::class)
        ->middleware(['throttle:register', EnsureEmailDeliveryAvailable::class])
        ->name('api.v1.auth.register');

    Route::post('email/verification-notification', ResendVerificationNotificationController::class)
        ->middleware(['throttle:email-verification', EnsureEmailDeliveryAvailable::class])
        ->name('api.v1.auth.email.verification-notification');

    Route::post('login', LoginController::class)
        ->middleware('throttle:login')
        ->name('api.v1.auth.login');

    // The second step of a login. Without `auth:web`: nobody is signed in yet.
    Route::get('two-factor-challenge', [TwoFactorChallengeController::class, 'show'])
        ->name('api.v1.auth.two-factor-challenge.show');

    Route::post('two-factor-challenge', [TwoFactorChallengeController::class, 'store'])
        ->middleware('throttle:two-factor-challenge')
        ->name('api.v1.auth.two-factor-challenge.store');

    Route::post('forgot-password', [PasswordController::class, 'forgot'])
        ->middleware(['throttle:password-reset', EnsureEmailDeliveryAvailable::class])
        ->name('api.v1.auth.password.forgot');

    Route::post('reset-password', [PasswordController::class, 'reset'])
        ->middleware('throttle:password-reset')
        ->name('api.v1.auth.password.reset');

    Route::middleware('auth:web')->group(function (): void {
        Route::get('user', CurrentUserController::class)->name('api.v1.auth.user');
        Route::post('logout', LogoutController::class)
            ->middleware(LogOutPendingTwoFactorLogin::class)
            ->name('api.v1.auth.logout');

        // Two-factor authentication. Enrolling is 404 while
        // SAKALA_TWO_FACTOR_ENABLED is off; an account that already enrolled
        // can still manage it (EnsureTwoFactorManageable).
        Route::get('two-factor', [TwoFactorController::class, 'show'])
            ->name('api.v1.auth.two-factor.show');

        Route::middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::TWO_FACTOR)->group(function (): void {
            Route::post('two-factor', [TwoFactorController::class, 'store'])
                ->middleware('throttle:two-factor-settings')
                ->name('api.v1.auth.two-factor.store');
            Route::post('two-factor/confirm', [TwoFactorController::class, 'confirm'])
                ->middleware('throttle:two-factor-enrol')
                ->name('api.v1.auth.two-factor.confirm');
        });

        Route::middleware(EnsureTwoFactorManageable::class)->group(function (): void {
            // The only one of these that checks a password or a code, so the
            // only one that shares the budget of the other password checks.
            Route::post('confirm', ConfirmIdentityController::class)
                ->middleware('throttle:account-security')
                ->name('api.v1.auth.confirm');
            Route::post('two-factor/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])
                ->middleware('throttle:two-factor-settings')
                ->name('api.v1.auth.two-factor.recovery-codes');
            Route::delete('two-factor', [TwoFactorController::class, 'destroy'])
                ->middleware('throttle:two-factor-settings')
                ->name('api.v1.auth.two-factor.destroy');
        });

        Route::put('password', [PasswordController::class, 'update'])
            ->middleware('throttle:account-security')
            ->name('api.v1.auth.password.update');

        Route::post('email/change', EmailChangeController::class)
            ->middleware(['throttle:account-security', EnsureEmailDeliveryAvailable::class])
            ->name('api.v1.auth.email.change');

        Route::get('legal-acceptance', [LegalAcceptanceController::class, 'show'])
            ->name('api.v1.auth.legal-acceptance.show');
        Route::post('legal-acceptance', [LegalAcceptanceController::class, 'store'])
            ->middleware('throttle:account-security')
            ->name('api.v1.auth.legal-acceptance');

        Route::get('account/export', [AccountController::class, 'export'])
            ->middleware('throttle:account-export')
            ->name('api.v1.auth.account.export');

        Route::delete('account', [AccountController::class, 'destroy'])
            ->middleware('throttle:account-security')
            ->name('api.v1.auth.account.destroy');

        // Campus email verification (ADR-025); 404 while SAKALA_CAMPUS_VERIFICATION_ENABLED is off.
        Route::middleware(EnsureRuntimeFeatureEnabled::class.':'.RuntimeFeatures::CAMPUS_VERIFICATION)
            ->prefix('institution-verification')
            ->group(function (): void {
                Route::get('/', [InstitutionVerificationController::class, 'show'])
                    ->name('api.v1.auth.institution-verification.show');
                Route::post('/', [InstitutionVerificationController::class, 'store'])
                    ->middleware(['throttle:campus-verification', EnsureEmailDeliveryAvailable::class])
                    ->name('api.v1.auth.institution-verification.store');
                Route::post('confirm', [InstitutionVerificationController::class, 'confirm'])
                    ->middleware('throttle:campus-verification')
                    ->name('api.v1.auth.institution-verification.confirm');
                Route::delete('/', [InstitutionVerificationController::class, 'destroy'])
                    ->middleware('throttle:campus-verification')
                    ->name('api.v1.auth.institution-verification.destroy');
            });
    });
});
