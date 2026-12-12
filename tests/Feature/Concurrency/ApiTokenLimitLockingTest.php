<?php

declare(strict_types=1);

use App\Actions\ApiToken\CreateApiTokenAction;
use App\Actions\Workspace\RemoveWorkspaceMemberAction;
use App\Data\ApiToken\CreateApiTokenData;
use App\Enums\ApiTokenScope;
use App\Enums\WorkspaceRole;
use App\Exceptions\ApiToken\ApiTokenLimitExceededException;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\WorkspaceMember;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    Notification::fake();
});

function lockingTokenData(string $workspaceId): CreateApiTokenData
{
    return new CreateApiTokenData('ci', $workspaceId, [ApiTokenScope::ProjectsRead], 30);
}

test('two creations for one account are serialized by the user row, so the last place is taken once', function (): void {
    config()->set('sakala.api_tokens.max_per_user', 1);
    $user = User::factory()->create();
    $workspaceId = (string) $user->personalWorkspace()->value('id');
    $action = app(CreateApiTokenAction::class);

    $blocked = whileTransactionHoldsLocks(
        holdLocks: fn () => $action->handle($user, lockingTokenData($workspaceId)),
        contend: fn () => $action->handle($user, lockingTokenData($workspaceId)),
    );

    expect(lockTimeoutTable($blocked))->toBe('users')
        ->and(fn () => $action->handle($user, lockingTokenData($workspaceId)))->toThrow(ApiTokenLimitExceededException::class);

    expect(PersonalAccessToken::query()->count())->toBe(1);
});

test('a token cannot be created for a member while their removal is running, and none is left behind', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = teamWorkspace($owner, [[$member, WorkspaceRole::Member]]);
    $membership = WorkspaceMember::query()->where('workspace_id', $team->id)->where('user_id', $member->id)->firstOrFail();

    $blocked = whileTransactionHoldsLocks(
        holdLocks: fn () => app(RemoveWorkspaceMemberAction::class)->handle($owner, $team, $membership),
        contend: fn () => app(CreateApiTokenAction::class)->handle($member, lockingTokenData($team->id)),
    );

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(fn () => app(CreateApiTokenAction::class)->handle($member, lockingTokenData($team->id)))->toThrow(ValidationException::class);

    expect(PersonalAccessToken::query()->count())->toBe(0);
});
