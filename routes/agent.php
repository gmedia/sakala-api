<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Agent\AgentController;
use App\Http\Controllers\Api\V1\Agent\AgentNodeControlController;
use App\Http\Middleware\EnsureAdminHasTwoFactor;
use App\Http\Middleware\EnsureAgentToken;
use App\Http\Middleware\LimitAgentHeartbeatPayload;
use App\Http\Middleware\LimitAgentReportPayload;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Agent Machine v1 Routes
|--------------------------------------------------------------------------
*/
Route::prefix('agent/v1')->group(function (): void {
    // Admin routes for agent provisioning: the Console session only, never a
    // personal access token (`auth:sanctum` would accept one).
    Route::middleware(['auth:web', EnsureAdminHasTwoFactor::class])->group(function (): void {
        Route::get('agents', [AgentController::class, 'index']);
        Route::post('agents', [AgentController::class, 'store']);
        Route::get('agents/{agent}', [AgentController::class, 'show'])->whereUuid('agent');
        Route::post('agents/{agent}/rotate', [AgentController::class, 'rotate'])->whereUuid('agent');
        Route::post('agents/{agent}/revoke', [AgentController::class, 'revoke'])->whereUuid('agent');
        Route::post('agents/{agent}/drain', [AgentNodeControlController::class, 'drain'])->whereUuid('agent');
        Route::post('agents/{agent}/resume', [AgentNodeControlController::class, 'resume'])->whereUuid('agent');
        Route::post('agents/{agent}/cleanup', [AgentNodeControlController::class, 'cleanup'])->whereUuid('agent');
    });

    // Machine routes for agent heartbeat, command polling, and lifecycle (Bearer token auth)
    Route::middleware(EnsureAgentToken::class)->group(function (): void {
        // Response is temporary (for #18 issue)
        Route::post('heartbeat', [AgentController::class, 'heartbeat'])
            ->middleware(LimitAgentHeartbeatPayload::class);

        // Desired lifecycle state restored by the agent before polling.
        Route::get('node-state', [AgentController::class, 'nodeState']);

        // Command lifecycle endpoints.
        Route::get('commands', [AgentController::class, 'pollCommands']);
        Route::post('commands/{command:uuid}/claim', [AgentController::class, 'claimCommand']);
        Route::post('commands/{command:uuid}/repository-credential', [AgentController::class, 'leaseRepositoryCredential']);
        Route::post('commands/{command:uuid}/events', [AgentController::class, 'reportEvents'])
            ->middleware(LimitAgentReportPayload::class);
        Route::post('commands/{command:uuid}/logs', [AgentController::class, 'reportLogs'])
            ->middleware(LimitAgentReportPayload::class);
        Route::post('commands/{command:uuid}/complete', [AgentController::class, 'completeCommand']);
        Route::post('commands/{command:uuid}/fail', [AgentController::class, 'failCommand']);
    });
});
