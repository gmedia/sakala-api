<?php

declare(strict_types=1);

use App\Actions\ApiToken\CreateApiTokenAction;
use App\Actions\ApiToken\RegenerateApiTokenAction;
use App\Actions\Workspace\RemoveWorkspaceMemberAction;
use App\Data\ApiToken\CreateApiTokenData;
use App\Enums\ApiTokenScope;
use App\Enums\WorkspaceRole;
use App\Exceptions\ApiToken\ApiTokenLimitExceededException;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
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

test('regenerating waits for a member removal at the workspace, before touching the token row, so the two cannot deadlock', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $team = teamWorkspace($owner, [[$member, WorkspaceRole::Member]]);
    $membership = WorkspaceMember::query()->where('workspace_id', $team->id)->where('user_id', $member->id)->firstOrFail();
    $token = app(CreateApiTokenAction::class)->handle($member, lockingTokenData($team->id))->token;

    $blocked = whileTransactionHoldsLocks(
        holdLocks: fn () => app(RemoveWorkspaceMemberAction::class)->handle($owner, $team, $membership),
        contend: fn () => app(RegenerateApiTokenAction::class)->handle($member, $token->id),
    );

    // Blocked at the workspace, which removal holds FOR UPDATE; it never took
    // the token row that removal deletes.
    expect(lockTimeoutTable($blocked))->toBe('workspaces')
        ->and(fn () => app(RegenerateApiTokenAction::class)->handle($member, $token->id))->toThrow(ModelNotFoundException::class);

    expect(PersonalAccessToken::query()->count())->toBe(0);
});

test('creating a token does not block an insert that references the user, such as an invitation it sends', function (): void {
    $user = User::factory()->create();
    $workspaceId = (string) $user->personalWorkspace()->value('id');
    $team = teamWorkspace(User::factory()->create(), [[$user, WorkspaceRole::Owner]]);

    DB::beginTransaction();

    try {
        app(CreateApiTokenAction::class)->handle($user, lockingTokenData($workspaceId));

        config(['database.connections.pgsql_secondary' => config('database.connections.'.DB::getDefaultConnection())]);
        DB::purge('pgsql_secondary');
        $secondary = DB::connection('pgsql_secondary');
        $secondary->statement('SET lock_timeout = 250');

        // The foreign key check of this insert takes FOR KEY SHARE on the user row.
        $secondary->table('workspace_invitations')->insert([
            'id' => (string) Str::uuid7(),
            'workspace_id' => $team->id,
            'email' => 'teman@example.com',
            'role' => WorkspaceRole::Member->value,
            'token_hash' => hash('sha256', 'x'),
            'status' => 'pending',
            'invited_by' => $user->id,
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        expect($secondary->table('workspace_invitations')->count())->toBe(1);
    } finally {
        DB::rollBack();
        DB::purge('pgsql_secondary');
    }
});
