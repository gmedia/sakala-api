<?php

declare(strict_types=1);

use App\Actions\Admin\ResetUserTwoFactorAction;
use App\Actions\ApiToken\CreateApiTokenAction;
use App\Actions\Auth\DisableTwoFactorAction;
use App\Actions\Workspace\ChangeWorkspaceMemberRoleAction;
use App\Actions\Workspace\SetTwoFactorRequirementAction;
use App\Data\ApiToken\CreateApiTokenData;
use App\Enums\ApiTokenScope;
use App\Enums\WorkspaceRole;
use App\Exceptions\TwoFactor\TwoFactorDisableRefusedException;
use App\Exceptions\TwoFactor\WorkspaceTwoFactorRequiredException;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Services\ApiToken\ApiTokenAuthentication;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    concurrencyRequiresPostgres();

    $this->artisan('migrate:fresh');
    enableTwoFactor();
    enableApiTokens();
    Notification::fake();
    $this->freezeTime();
});

test('an owner cannot turn the factor off while requiring it of the team', function (): void {
    $owner = User::factory()->create();
    enrolInTwoFactor($owner);
    $team = teamWorkspace($owner);
    $disable = fn () => app(DisableTwoFactorAction::class)->handle($owner);

    $blocked = whileTransactionHoldsLocks(fn () => app(SetTwoFactorRequirementAction::class)->handle($owner, $team, true), $disable);

    expect(lockTimeoutTable($blocked))->toBe('users')
        ->and($disable)->toThrow(TwoFactorDisableRefusedException::class)
        ->and($owner->hasTwoFactorEnabled())->toBeTrue();
});

test('requiring it waits for the owner turning the factor off, and is then refused', function (Closure $lose): void {
    $admin = adminApiAdmin();
    $owner = User::factory()->create();
    enrolInTwoFactor($owner);
    $team = teamWorkspace($owner);
    $require = fn () => app(SetTwoFactorRequirementAction::class)->handle($owner, $team, true);

    $blocked = whileTransactionHoldsLocks(fn () => $lose(User::query()->findOrFail($owner->id), $admin), $require);

    expect(lockTimeoutTable($blocked))->toBe('users')
        ->and($require)->toThrow(AuthenticationException::class)
        ->and($team->refresh()->two_factor_required_at)->toBeNull();
})->with([
    'disable' => [static fn (User $owner) => app(DisableTwoFactorAction::class)->handle($owner)],
    'admin reset' => [static fn (User $owner, User $admin) => app(ResetUserTwoFactorAction::class)->handle($admin, $owner, 'tes')],
]);

test('requiring it waits for a demotion of the actor, and is then refused', function (): void {
    $owner = User::factory()->create();
    enrolInTwoFactor($owner);
    $other = User::factory()->create();
    $team = teamWorkspace($owner, [[$other, WorkspaceRole::Owner]]);
    $membership = WorkspaceMember::query()->where('workspace_id', $team->id)->where('user_id', $owner->id)->sole();
    $require = fn () => app(SetTwoFactorRequirementAction::class)->handle($owner, $team, true);

    $blocked = whileTransactionHoldsLocks(fn () => app(ChangeWorkspaceMemberRoleAction::class)->handle($other, $team, $membership, WorkspaceRole::Member), $require);

    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and($require)->toThrow(AuthorizationException::class)
        ->and($team->refresh()->two_factor_required_at)->toBeNull();
});

test('a member promoted to owner cannot turn the factor off in the same moment', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    enrolInTwoFactor($member);
    $team = requiringTeam($owner, [[$member, WorkspaceRole::Member]]);
    $membership = WorkspaceMember::query()->where('user_id', $member->id)->where('workspace_id', $team->id)->sole();
    $disable = fn () => app(DisableTwoFactorAction::class)->handle($member);

    $blocked = whileTransactionHoldsLocks(fn () => app(ChangeWorkspaceMemberRoleAction::class)->handle($owner, $team, $membership, WorkspaceRole::Owner), $disable);

    expect(lockTimeoutTable($blocked))->toBe('users')
        ->and($disable)->toThrow(TwoFactorDisableRefusedException::class);
});

test('a token request that waited for the requirement is refused, and one that came first makes a token that does not work', function (): void {
    $owner = User::factory()->create();
    enrolInTwoFactor($owner);
    $member = User::factory()->create();
    $team = teamWorkspace($owner, [[$member, WorkspaceRole::Member]]);
    $create = fn () => app(CreateApiTokenAction::class)->handle($member, new CreateApiTokenData('ci', $team->id, [ApiTokenScope::ProjectsRead], 30));
    $require = fn () => app(SetTwoFactorRequirementAction::class)->handle($owner, $team, true);

    $blocked = whileTransactionHoldsLocks($create, $require);
    expect(lockTimeoutTable($blocked))->toBe('workspaces');

    $blocked = whileTransactionHoldsLocks($require, $create);
    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and($create)->toThrow(WorkspaceTwoFactorRequiredException::class);

    $token = PersonalAccessToken::query()->sole();
    expect(app(ApiTokenAuthentication::class)($token, true))->toBeFalse();
    enrolInTwoFactor($member);
    expect(app(ApiTokenAuthentication::class)($token, true))->toBeTrue();
});
