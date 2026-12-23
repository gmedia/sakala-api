<?php

declare(strict_types=1);

use App\Actions\Workspace\CheckWorkspaceQuotasAction;
use App\Models\LimitProfile;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceQuotaState;
use App\Notifications\UserAlertNotification;
use App\Notifications\Workspace\QuotaNoticeMailNotification;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    concurrencyRequiresPostgres();
    $this->artisan('migrate:fresh');
    config(['sakala.quota_notices.enabled' => true]);
    Notification::fake();
});

test('a second run waits for the first on the workspace, and tells nothing twice', function (): void {
    $owner = User::factory()->create();
    // Only the team is looked at.
    Workspace::query()->delete();
    $workspace = teamWorkspace($owner, attributes: ['limit_profile_id' => LimitProfile::factory()->create(['max_projects' => 5])->id]);
    Project::factory()->count(4)->inWorkspace($workspace, $owner)->create();
    $run = static fn (): array => app(CheckWorkspaceQuotasAction::class)->handle();

    $blocked = whileTransactionHoldsLocks(
        fn () => $run(),
        function () use ($run): void {
            // The sweep reports a failing workspace and goes on; the test wants the failure itself.
            $reported = null;
            app(ExceptionHandler::class)->reportable(function (QueryException $exception) use (&$reported): bool {
                $reported = $exception;

                return false;
            });
            expect($run()['failed'])->toBe(1);

            throw $reported;
        },
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and($run())->toBe(['checked' => 1, 'notified' => 0, 'emailed' => 0, 'failed' => 0])
        ->and(WorkspaceQuotaState::query()->where('quota', 'projects')->count())->toBe(1);
    Notification::assertSentToTimes($owner, UserAlertNotification::class, 1);
    Notification::assertSentToTimes($owner, QuotaNoticeMailNotification::class, 1);
});
