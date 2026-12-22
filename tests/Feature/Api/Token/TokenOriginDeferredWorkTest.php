<?php

declare(strict_types=1);

use App\Actions\Attachment\RedeployAfterCredentialRotationAction;
use App\Actions\Database\DeployAfterDatabaseReadyAction;
use App\Actions\Project\ServeStaticFilesAction;
use App\Actions\Workspace\RemoveWorkspaceMemberAction;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\AttachedRedeploySkipReason;
use App\Enums\DeploymentStatus;
use App\Enums\RuntimeStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceRole;
use App\Models\AgentNode;
use App\Models\DatabaseAttachment;
use App\Models\Deployment;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Database\ProjectDatabaseAttacher;
use App\Support\ApiToken\ApiTokenOrigin;
use App\Support\Attachment\CredentialRotation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * Work that runs later as a requester read again from the database (api
 * #130, PR C): a database that became ready, a credential rotation's
 * redeploys, and the static-files migration. When the request came in with a
 * personal access token, that work acts as the token again
 * (requested_via_token_id, ApiTokenOrigin): never an admin, bound to the
 * token's workspace, and nothing once the token is gone. A Console request
 * keeps the admin's powers, as before.
 *
 * Each case uses an admin who was a member when asking and is a viewer by the
 * time the work runs: only the admin bypass could still deploy. The project
 * can also have moved to another workspace meanwhile, or the requester have
 * left this one.
 */

uses(RefreshDatabase::class);

beforeEach(function (): void {
    enableApiTokens();
    Queue::fake();
    Http::fake([
        'api.github.com/repos/*/commits*' => Http::response([
            ['sha' => '4e5f60718293a4b5c6d7e8f9012345678a1b2c3d', 'commit' => ['message' => 'feat: later']],
        ], 200),
        '*' => Http::response([], 404),
    ]);
});

/** How the request was made, and what happened to the requester or the token before the work ran. */
const TOKEN_ORIGIN_CASES = [
    'Console session, then demoted' => [['token' => false, 'demote' => true, 'revoke' => false, 'move' => false, 'leave' => null, 'started' => true]],
    'token, then demoted' => [['token' => true, 'demote' => true, 'revoke' => false, 'move' => false, 'leave' => null, 'started' => false]],
    'token, still a member' => [['token' => true, 'demote' => false, 'revoke' => false, 'move' => false, 'leave' => null, 'started' => true]],
    'token revoked meanwhile' => [['token' => true, 'demote' => false, 'revoke' => true, 'move' => false, 'leave' => null, 'started' => false]],
    'Console session, project moved' => [['token' => false, 'demote' => false, 'revoke' => false, 'move' => true, 'leave' => null, 'started' => true]],
    'token, project moved to another workspace of the same member' => [['token' => true, 'demote' => false, 'revoke' => false, 'move' => true, 'leave' => null, 'started' => false]],
    'Console session, owner removed' => [['token' => false, 'demote' => false, 'revoke' => false, 'move' => false, 'leave' => 'removed', 'started' => true]],
    'token, owner removed from the workspace' => [['token' => true, 'demote' => false, 'revoke' => false, 'move' => false, 'leave' => 'removed', 'started' => false]],
    'token, owner removed but the token row left behind' => [['token' => true, 'demote' => false, 'revoke' => false, 'move' => false, 'leave' => 'row', 'started' => false]],
];

/** @return array{admin: User, workspace: Workspace, token: PersonalAccessToken} */
function tokenOriginAdminMember(): array
{
    $owner = User::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $workspace = teamWorkspace($owner, [[$admin, WorkspaceRole::Member]]);

    return ['admin' => $admin, 'workspace' => $workspace, 'token' => issueApiToken($admin, $workspace)->token];
}

/** The admin as the request saw them: with the token attached, or as a Console session. */
function tokenOriginRequester(User $admin, PersonalAccessToken $token, bool $viaToken): User
{
    $requester = User::query()->findOrFail($admin->id);

    if ($viaToken) {
        $requester->withAccessToken($token);
    }

    return $requester;
}

/** What happens between the request and the work. */
function tokenOriginMeanwhile(User $admin, Workspace $workspace, PersonalAccessToken $token, array $case, Project $project): void
{
    if ($case['demote']) {
        WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $admin->id)->update(['role' => WorkspaceRole::Viewer]);
    }

    if ($case['revoke']) {
        $token->delete();
    }

    // The admin is a member there too, so only the token's workspace can refuse.
    if ($case['move']) {
        $other = teamWorkspace(User::factory()->create(), [[$admin, WorkspaceRole::Member]]);
        $project->fresh()?->update(['workspace_id' => $other->id]);
    }

    if ($case['leave'] === 'removed') {
        $membership = WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $admin->id)->sole();
        app(RemoveWorkspaceMemberAction::class)->handle(User::query()->findOrFail($workspace->members()->where('role', WorkspaceRole::Owner)->value('user_id')), $workspace, $membership);

        expect(PersonalAccessToken::query()->whereKey($token->id)->exists())->toBeFalse();
    }

    // What removing class staff at the moment a token is made can leave (docs/AUTHENTICATION.md, "Siklus hidup").
    if ($case['leave'] === 'row') {
        WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $admin->id)->delete();
    }
}

/** A node that runs projects and hosts databases, with its endpoint reported. */
function tokenOriginNode(): AgentNode
{
    return databaseNode(overrides: [
        'capabilities' => ['docker-runtime', 'dockerfile-build', 'railpack-build', 'caddy-file-routing', AgentCommandType::MANAGED_POSTGRES_CAPABILITY],
        'metadata' => [
            'workloads' => [],
            'database' => ['endpoint' => ['host' => DATABASE_NODE_HOST, 'port' => DATABASE_NODE_PORT]],
        ],
    ]);
}

// ─── The origin itself ───────────────────────────────────────────────────────

test('the origin is the token of a token request, and none for a session', function (): void {
    ['admin' => $admin, 'token' => $token] = tokenOriginAdminMember();

    expect(ApiTokenOrigin::idOf(null))->toBeNull()
        ->and(ApiTokenOrigin::idOf(tokenOriginRequester($admin, $token, false)))->toBeNull()
        ->and(ApiTokenOrigin::idOf(tokenOriginRequester($admin, $token, true)))->toBe($token->id);
});

test('acting as the origin attaches the live token to a copy, and an empty one once it is gone, expired, or another account\'s', function (): void {
    ['admin' => $admin, 'workspace' => $workspace, 'token' => $token] = tokenOriginAdminMember();
    $project = Project::factory()->inWorkspace($workspace)->create();

    expect(ApiTokenOrigin::actAs($admin, null))->toBe($admin)
        ->and(ApiTokenOrigin::actAs(null, $token->id))->toBeNull();

    $acting = ApiTokenOrigin::actAs($admin, $token->id);

    expect($acting)->not->toBe($admin)
        ->and($admin->actsThroughAccessToken())->toBeFalse()
        ->and($acting?->isAdmin())->toBeFalse()
        ->and($acting?->currentAccessToken()?->getKey())->toBe($token->id)
        ->and(Gate::forUser($acting)->allows('deploy', $project))->toBeTrue();

    $expired = issueApiToken($admin, $workspace, expiresAt: now()->subMinute())->token;
    $someoneElses = issueApiToken(User::factory()->create(), $workspace)->token;

    foreach ([$expired->id, $someoneElses->id, $token->id + 1000] as $gone) {
        $acting = ApiTokenOrigin::actAs($admin, $gone);

        expect($acting?->isAdmin())->toBeFalse()
            ->and(Gate::forUser($acting)->allows('view', $project))->toBeFalse();
    }
});

test('a token request records its origin where deferred work reads it: deployment, database attachment, rotation', function (): void {
    ['admin' => $admin, 'workspace' => $workspace, 'token' => $token] = tokenOriginAdminMember();
    $node = tokenOriginNode();
    $project = Project::factory()->inWorkspace($workspace)->create(['branch' => 'main']);
    $database = databaseIn($workspace, $node);

    $attachment = app(ProjectDatabaseAttacher::class)->attach($admin, $database, $project, tokenOriginRequester($admin, $token, true));

    expect($attachment->fresh()->deploy_requested_via_token_id)->toBe($token->id)
        ->and(CredentialRotation::requestContext(tokenOriginRequester($admin, $token, true), true))->toMatchArray([ApiTokenOrigin::CONTEXT_KEY => $token->id])
        ->and(CredentialRotation::requestContext(tokenOriginRequester($admin, $token, false), true))->not->toHaveKey(ApiTokenOrigin::CONTEXT_KEY);
});

// ─── The three deferred jobs ─────────────────────────────────────────────────

test('a database that becomes ready deploys as the token it was asked with', function (array $case): void {
    ['admin' => $admin, 'workspace' => $workspace, 'token' => $token] = tokenOriginAdminMember();
    $node = tokenOriginNode();
    $project = Project::factory()->inWorkspace($workspace)->create(['branch' => 'main']);
    $database = databaseIn($workspace, $node);

    app(ProjectDatabaseAttacher::class)->attach($admin, $database, $project, tokenOriginRequester($admin, $token, $case['token']));
    tokenOriginMeanwhile($admin, $workspace, $token, $case, $project);

    app(DeployAfterDatabaseReadyAction::class)->handle($database->id);

    $attachment = DatabaseAttachment::query()->where('project_id', $project->id)->sole();
    $deployment = Deployment::query()->where('project_id', $project->id)->first();

    if ($case['started']) {
        expect($deployment)->not->toBeNull()
            ->and($attachment->deploy_deployment_id)->toBe($deployment?->id)
            ->and($deployment?->requested_via_token_id)->toBe($case['token'] ? $token->id : null);
    } else {
        expect($deployment)->toBeNull()
            ->and($attachment->deploy_skipped_reason)->toBe(AttachedRedeploySkipReason::RequesterCannotDeploy->value);
    }
})->with(TOKEN_ORIGIN_CASES);

test('a credential rotation redeploys as the token it was asked with', function (array $case): void {
    ['admin' => $admin, 'workspace' => $workspace, 'token' => $token] = tokenOriginAdminMember();
    $node = tokenOriginNode();
    $database = databaseIn($workspace, $node);
    $project = Project::factory()->inWorkspace($workspace)->create(['branch' => 'main', 'runtime_status' => RuntimeStatus::Running]);
    $live = Deployment::factory()->for($project)->create([
        'status' => DeploymentStatus::Succeeded,
        'sequence' => 1,
        'branch' => 'main',
        'commit_sha' => 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678',
        'agent_node_id' => $node->id,
    ]);
    $project->update(['active_deployment_id' => $live->id]);
    attachDatabase($database, $project);

    $command = issuedDatabaseCommand($database, AgentCommandType::RotateDatabasePassword, AgentCommandStatus::Succeeded);
    $command->update(['request_context' => CredentialRotation::requestContext(tokenOriginRequester($admin, $token, $case['token']), true)]);
    tokenOriginMeanwhile($admin, $workspace, $token, $case, $project);

    app(RedeployAfterCredentialRotationAction::class)->handle($command->id);

    $redeploy = Deployment::query()->where('project_id', $project->id)->whereKeyNot($live->id)->first();
    $recorded = $command->fresh()->request_context[CredentialRotation::REDEPLOYS_KEY][0];

    if ($case['started']) {
        expect($redeploy)->not->toBeNull()
            ->and($recorded['deployment_id'])->toBe($redeploy?->id)
            ->and($redeploy?->requested_via_token_id)->toBe($case['token'] ? $token->id : null);
    } else {
        expect($redeploy)->toBeNull()
            ->and($recorded['skipped_reason'])->toBe(AttachedRedeploySkipReason::RequesterCannotDeploy->value);
    }
})->with(TOKEN_ORIGIN_CASES);

test('the static-files migration redeploys a live version deployed with a token as that token', function (array $case): void {
    config(['sakala.static_files.enabled' => true]);
    rollbackNode([...ROLLBACK_CAPABILITIES, AgentNode::STATIC_FILES_CAPABILITY]);
    ['team' => $team, 'project' => $project] = rollbackProject([], [
        ...inspectedProjectAttributes(railpackStackInspection('vite-spa')),
        'root_directory' => null,
        'build_command' => null,
        'start_command' => null,
        'release_command' => null,
        'configured_port' => null,
    ]);
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $workspace = $team['workspace'];
    addWorkspaceMember($workspace, $admin, WorkspaceRole::Member);
    $token = issueApiToken($admin, $workspace)->token;

    // Deployed through the real action, as the token's request would.
    $live = rollbackSucceed(rollbackDeploy($project, tokenOriginRequester($admin, $token, $case['token']), ROLLBACK_OLD_COMMIT))->fresh();

    expect($live->requested_via_token_id)->toBe($case['token'] ? $token->id : null);

    tokenOriginMeanwhile($admin, $workspace, $token, $case, $project);

    $action = app(ServeStaticFilesAction::class);
    [$outcome] = $action->redeploy($action->candidates([$project->id]));

    if ($case['started']) {
        $redeploy = Deployment::query()->findOrFail($outcome->outcome?->deploymentId);

        expect($redeploy->requested_by)->toBe($admin->id)
            ->and($redeploy->requested_via_token_id)->toBe($case['token'] ? $token->id : null);
    } else {
        expect($outcome->outcome?->skippedReason)->toBe(AttachedRedeploySkipReason::RequesterCannotDeploy)
            ->and(Deployment::query()->where('project_id', $project->id)->count())->toBe(1);
    }
})->with(TOKEN_ORIGIN_CASES);

test('the static-files migration skips a token deployment whose account is gone instead of acting as the creator', function (): void {
    config(['sakala.static_files.enabled' => true]);
    rollbackNode([...ROLLBACK_CAPABILITIES, AgentNode::STATIC_FILES_CAPABILITY]);
    ['team' => $team, 'project' => $project] = rollbackProject([], [
        ...inspectedProjectAttributes(railpackStackInspection('vite-spa')),
        'root_directory' => null,
        'build_command' => null,
        'start_command' => null,
        'release_command' => null,
        'configured_port' => null,
    ]);
    $member = User::factory()->create();
    addWorkspaceMember($team['workspace'], $member, WorkspaceRole::Member);
    $token = issueApiToken($member, $team['workspace'])->token;
    $live = rollbackSucceed(rollbackDeploy($project, tokenOriginRequester($member, $token, true), ROLLBACK_OLD_COMMIT));
    // What deleting the account leaves behind.
    $live->fresh()?->update(['requested_by' => null]);

    $action = app(ServeStaticFilesAction::class);
    [$outcome] = $action->redeploy($action->candidates([$project->id]));

    expect($outcome->outcome?->skippedReason)->toBe(AttachedRedeploySkipReason::RequesterCannotDeploy)
        ->and(Deployment::query()->where('project_id', $project->id)->count())->toBe(1);
});

test('with the flag off the origin reaches nothing', function (): void {
    $user = User::factory()->create();
    $workspace = teamWorkspace($user);
    $project = Project::factory()->inWorkspace($workspace, $user)->create();
    $token = issueApiToken($user, $workspace)->token;

    expect(ApiTokenOrigin::actAs($user, $token->id)?->can('deploy', $project))->toBeTrue();

    config()->set('sakala.api_tokens.enabled', false);

    expect(ApiTokenOrigin::actAs($user, $token->id)?->can('deploy', $project))->toBeFalse();
});
