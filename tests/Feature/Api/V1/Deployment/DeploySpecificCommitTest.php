<?php

declare(strict_types=1);

use App\Actions\Deployment\CreateDeploymentAction;
use App\Enums\DeploymentBuildMode;
use App\Enums\DeploymentTrigger;
use App\Enums\GithubInstallationStatus;
use App\Models\AgentNode;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\GithubInstallation;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Services\GitHub\GithubBranchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

/** The branch head GitHub answers when nobody names a commit. */
const PINNED_BRANCH_HEAD = '3333333333333333333333333333333333333333';

/** A commit in `main`'s history that no deployment ran. */
const PINNED_UNDEPLOYED_COMMIT = 'abcdef0123456789abcdef0123456789abcdef01';

beforeEach(function (): void {
    Mail::fake();
});

/**
 * GitHub's compare answer for `main...<commit>`: `behind` (an ancestor of the
 * head), `identical` (the head), or `ahead`/`diverged` (not on the branch).
 */
function pinnedCompare(string $sha, string $status = 'behind', string $message = "fix: pinned\n\nbody"): array
{
    return [
        'status' => $status,
        'merge_base_commit' => [
            'sha' => $status === 'behind' || $status === 'identical' ? $sha : PINNED_BRANCH_HEAD,
            'commit' => ['message' => $message],
        ],
        'commits' => [],
    ];
}

/** GitHub answers the compare with `$compare` (a body, or a status code for an empty error) and the head for the branch. */
function pinnedGithub(array|int $compare): void
{
    Http::fake([
        'api.github.com/repos/*/compare/*' => is_int($compare)
            ? Http::response(['message' => 'error'], $compare)
            : Http::response($compare, 200),
        'api.github.com/repos/*/commits*' => Http::response([
            ['sha' => PINNED_BRANCH_HEAD, 'commit' => ['message' => 'feat: head']],
        ], 200),
    ]);
}

/** GitHub finds each of `$commits` in `main`'s history (one fake for the whole test: a later fake would not replace it). */
function pinnedGithubOnBranch(string ...$commits): void
{
    $stubs = [];

    foreach ($commits as $commit) {
        $stubs["api.github.com/repos/*/compare/main...{$commit}"] = Http::response(pinnedCompare($commit), 200);
    }

    Http::fake([
        ...$stubs,
        'api.github.com/repos/*/commits*' => Http::response([
            ['sha' => PINNED_BRANCH_HEAD, 'commit' => ['message' => 'feat: head']],
        ], 200),
    ]);
}

/**
 * Two live versions with the same settings and variables, so each one's
 * image fits the project as it is now: the old commit (kept as `previous`)
 * and the new one (live).
 *
 * @return array{team: array{workspace: Workspace, owner: User, member: User, viewer: User, outsider: User, admin: User}, project: Project, node: AgentNode, old: Deployment, live: Deployment}
 */
function pinnedTwoVersions(array $capabilities = ROLLBACK_CAPABILITIES, array $profile = []): array
{
    $node = rollbackNode($capabilities);
    ['team' => $team, 'project' => $project] = rollbackProject(['APP_NAME' => 'one'], profile: $profile);

    $old = rollbackSucceed(rollbackDeploy($project, $team['owner'], ROLLBACK_OLD_COMMIT));
    $live = rollbackSucceed(rollbackDeploy($project, $team['owner'], ROLLBACK_NEW_COMMIT));

    return ['team' => $team, 'project' => $project->fresh(), 'node' => $node, 'old' => $old->fresh(), 'live' => $live->fresh()];
}

function pinnedDeploy(Project $project, User $user, array $body = [], array $headers = []): TestResponse
{
    return test()->actingAs($user, 'web')->withHeaders($headers)
        ->postJson("/api/v1/app/projects/{$project->id}/deployments", ['branch' => 'main', ...$body]);
}

function pinnedDeployment(TestResponse $response): Deployment
{
    return Deployment::query()->findOrFail($response->assertCreated()->json('data.id'));
}

// ─── What it deploys ─────────────────────────────────────────────────────────

test('a member deploys a commit from the branch history; the agent gets its full SHA', function (): void {
    pinnedGithub(pinnedCompare(PINNED_UNDEPLOYED_COMMIT));
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();

    $response = pinnedDeploy($project, $team['member'], ['commit_sha' => PINNED_UNDEPLOYED_COMMIT])
        ->assertCreated()
        ->assertJsonPath('data.trigger', 'manual')
        ->assertJsonPath('data.commit_sha', PINNED_UNDEPLOYED_COMMIT)
        ->assertJsonPath('data.commit_message', 'fix: pinned')
        ->assertJsonPath('data.triggered_by', ['kind' => 'user', 'name' => $team['member']->name, 'user_id' => $team['member']->id])
        ->assertJsonPath('data.build.mode', 'built');

    $deployment = pinnedDeployment($response);
    expect(rollbackPayload($deployment)['commit_sha'])->toBe(PINNED_UNDEPLOYED_COMMIT)
        // The project's current settings, not a recorded set.
        ->and($deployment->settings_source_deployment_id)->toBeNull()
        ->and($deployment->rollback_target_deployment_id)->toBeNull();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/compare/main...'.PINNED_UNDEPLOYED_COMMIT));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/commits'));
});

test('an abbreviated or uppercase SHA resolves to the full lowercase SHA GitHub names', function (string $typed): void {
    pinnedGithub(pinnedCompare(PINNED_UNDEPLOYED_COMMIT));
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();

    pinnedDeploy($project, $team['owner'], ['commit_sha' => $typed])
        ->assertCreated()
        ->assertJsonPath('data.commit_sha', PINNED_UNDEPLOYED_COMMIT);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/compare/main...'.strtolower(trim($typed))));
})->with([
    'seven characters' => ['abcdef0'],
    'uppercase' => ['ABCDEF0123'],
    'padded' => ['  abcdef0123  '],
]);

test('the branch head itself is accepted', function (): void {
    pinnedGithub(pinnedCompare(PINNED_BRANCH_HEAD, 'identical'));
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();

    pinnedDeploy($project, $team['owner'], ['commit_sha' => PINNED_BRANCH_HEAD])
        ->assertCreated()
        ->assertJsonPath('data.commit_sha', PINNED_BRANCH_HEAD);
});

test('a branch name with a slash goes into the compare path as GitHub expects', function (): void {
    pinnedGithub(pinnedCompare(PINNED_UNDEPLOYED_COMMIT));
    rollbackNode();
    ['team' => $team, 'project' => $project] = rollbackProject(attributes: ['branch' => 'release/v1.0']);

    test()->actingAs($team['owner'], 'web')
        ->postJson("/api/v1/app/projects/{$project->id}/deployments", ['branch' => 'release/v1.0', 'commit_sha' => PINNED_UNDEPLOYED_COMMIT])
        ->assertCreated();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/compare/release/v1.0...'.PINNED_UNDEPLOYED_COMMIT));
});

test('a token deploying a commit is audited without its IP or user agent', function (): void {
    enableApiTokens();
    pinnedGithub(pinnedCompare(PINNED_UNDEPLOYED_COMMIT));
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();
    $token = issueApiToken($team['owner'], $team['workspace'])->plainTextToken;

    tokenApiCall($this, $token, 'POST', "/api/token/v1/projects/{$project->id}/deployments", ['branch' => 'main', 'commit_sha' => PINNED_UNDEPLOYED_COMMIT])
        ->assertCreated();

    $event = AuditEvent::query()->where('action', CreateDeploymentAction::COMMIT_REQUESTED_AUDIT_ACTION)->sole();

    expect($event->ip_address)->toBeNull()
        ->and($event->user_agent)->toBeNull();
});

// ─── Refusals ────────────────────────────────────────────────────────────────

test('a malformed commit is refused on commit_sha before GitHub is asked', function (mixed $value): void {
    Http::preventStrayRequests();
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();
    $before = Deployment::query()->count();

    pinnedDeploy($project, $team['owner'], ['commit_sha' => $value])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('commit_sha');

    expect(Deployment::query()->count())->toBe($before);
})->with([
    'too short' => ['abcdef'],
    'too long' => [str_repeat('a', 41)],
    'not hexadecimal' => ['abcdefg'],
    'a branch name' => ['main'],
    'a number' => [1234567],
    'an array' => [['abcdef0']],
]);

test('a commit that is not on the branch is refused on commit_sha', function (string $status): void {
    pinnedGithub(pinnedCompare(PINNED_UNDEPLOYED_COMMIT, $status));
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();
    $before = Deployment::query()->count();

    $response = pinnedDeploy($project, $team['owner'], ['commit_sha' => PINNED_UNDEPLOYED_COMMIT])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('commit_sha');

    expect($response->json('errors.commit_sha.0'))->toContain('bukan bagian dari branch main')
        ->and(Deployment::query()->count())->toBe($before);
})->with(['ahead', 'diverged']);

test('a commit GitHub does not know is refused on commit_sha', function (int $status): void {
    pinnedGithub($status);
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();

    $response = pinnedDeploy($project, $team['owner'], ['commit_sha' => PINNED_UNDEPLOYED_COMMIT])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('commit_sha');

    expect($response->json('errors.commit_sha.0'))->toContain('tidak ditemukan');
})->with([404, 422]);

test('GitHub failing answers 503 GITHUB_UNAVAILABLE', function (): void {
    pinnedGithub(502);
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();

    pinnedDeploy($project, $team['owner'], ['commit_sha' => PINNED_UNDEPLOYED_COMMIT])
        ->assertStatus(503)
        ->assertJsonPath('code', 'GITHUB_UNAVAILABLE');
});

test('while GitHub rate limits, a commit this project deployed is accepted and an unknown one is not', function (): void {
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();
    Http::fake(['api.github.com/*' => Http::response(['message' => 'API rate limit exceeded'], 429, ['Retry-After' => '30'])]);

    pinnedDeploy($project, $team['owner'], ['commit_sha' => substr(ROLLBACK_OLD_COMMIT, 0, 7)])
        ->assertCreated()
        ->assertJsonPath('data.commit_sha', ROLLBACK_OLD_COMMIT)
        ->assertJsonPath('data.commit_message', 'feat: commit '.ROLLBACK_OLD_COMMIT);

    pinnedDeploy($project, $team['owner'], ['commit_sha' => PINNED_UNDEPLOYED_COMMIT])
        ->assertStatus(503)
        ->assertJsonPath('code', 'GITHUB_RATE_LIMITED');
});

test('viewers and outsiders cannot deploy a commit', function (string $role): void {
    Http::preventStrayRequests();
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();
    $before = Deployment::query()->count();

    pinnedDeploy($project, $team[$role], ['commit_sha' => PINNED_UNDEPLOYED_COMMIT])->assertForbidden();

    expect(Deployment::query()->count())->toBe($before);
})->with(['viewer', 'outsider']);

test('a commit on another branch than the project\'s is refused like any branch change', function (): void {
    Http::preventStrayRequests();
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();

    test()->actingAs($team['owner'], 'web')
        ->postJson("/api/v1/app/projects/{$project->id}/deployments", ['branch' => 'develop', 'commit_sha' => PINNED_UNDEPLOYED_COMMIT])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('branch');
});

// ─── Images and the build rate ───────────────────────────────────────────────

test('the live commit reuses the live image, like Redeploy', function (): void {
    pinnedGithub(pinnedCompare(ROLLBACK_NEW_COMMIT, 'identical'));
    ['team' => $team, 'project' => $project, 'live' => $live] = pinnedTwoVersions();

    pinnedDeploy($project, $team['owner'], ['commit_sha' => ROLLBACK_NEW_COMMIT])
        ->assertCreated()
        ->assertJsonPath('data.build.mode', 'reused')
        ->assertJsonPath('data.build.image_source_deployment_id', $live->id);
});

test('the previous commit reuses the image the node keeps as previous', function (): void {
    pinnedGithub(pinnedCompare(ROLLBACK_OLD_COMMIT));
    ['team' => $team, 'project' => $project, 'old' => $old] = pinnedTwoVersions();
    expect($project->previous_active_deployment_id)->toBe($old->id);

    $deployment = pinnedDeployment(pinnedDeploy($project, $team['owner'], ['commit_sha' => ROLLBACK_OLD_COMMIT]));

    expect($deployment->build_mode)->toBe(DeploymentBuildMode::Reused)
        ->and($deployment->image_source_deployment_id)->toBe($old->id)
        ->and(rollbackPayload($deployment)['reuse_image_from_deployment_id'])->toBe($old->id)
        ->and(rollbackPayload($deployment)['commit_sha'])->toBe(ROLLBACK_OLD_COMMIT);
});

test('the previous commit builds where the node does not keep a previous image', function (): void {
    pinnedGithub(pinnedCompare(ROLLBACK_OLD_COMMIT));
    $capabilities = array_values(array_diff(ROLLBACK_CAPABILITIES, [AgentNode::IMAGE_ROLLBACK_CAPABILITY]));
    ['team' => $team, 'project' => $project] = pinnedTwoVersions($capabilities);

    pinnedDeploy($project, $team['owner'], ['commit_sha' => ROLLBACK_OLD_COMMIT])
        ->assertCreated()
        ->assertJsonPath('data.build.mode', 'built');
});

test('the previous commit builds when a build setting changed since', function (): void {
    pinnedGithub(pinnedCompare(ROLLBACK_OLD_COMMIT));
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();
    $project->update(['build_command' => 'npm run build:v2']);

    pinnedDeploy($project, $team['owner'], ['commit_sha' => ROLLBACK_OLD_COMMIT])
        ->assertCreated()
        ->assertJsonPath('data.build.mode', 'built');
});

test('force_build builds the chosen commit even when its image is kept', function (): void {
    pinnedGithub(pinnedCompare(ROLLBACK_OLD_COMMIT));
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();

    pinnedDeploy($project, $team['owner'], ['commit_sha' => ROLLBACK_OLD_COMMIT, 'force_build' => true])
        ->assertCreated()
        ->assertJsonPath('data.build.mode', 'built')
        ->assertJsonPath('data.commit_sha', ROLLBACK_OLD_COMMIT);
});

test('a chosen commit that builds is held to the build rate; one that reuses is not', function (): void {
    // Both versions built in the last hour: the workspace is at its limit of 2.
    pinnedGithubOnBranch(PINNED_UNDEPLOYED_COMMIT, ROLLBACK_OLD_COMMIT);
    ['team' => $team, 'project' => $project] = pinnedTwoVersions(profile: ['max_builds_per_hour' => 2]);

    pinnedDeploy($project, $team['owner'], ['commit_sha' => PINNED_UNDEPLOYED_COMMIT])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'BUILD_RATE_LIMIT_EXCEEDED');

    pinnedDeploy($project, $team['owner'], ['commit_sha' => ROLLBACK_OLD_COMMIT])
        ->assertCreated()
        ->assertJsonPath('data.build.mode', 'reused');
});

// ─── Idempotency, auto-deploy, and audit ─────────────────────────────────────

test('the same idempotency key returns the same deployment, and another commit with it conflicts', function (): void {
    pinnedGithub(pinnedCompare(PINNED_UNDEPLOYED_COMMIT));
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();
    $headers = ['Idempotency-Key' => 'pinned-key-1'];

    $first = pinnedDeploy($project, $team['owner'], ['commit_sha' => PINNED_UNDEPLOYED_COMMIT], $headers)->assertCreated();
    $again = pinnedDeploy($project, $team['owner'], ['commit_sha' => 'abcdef0'], $headers)->assertCreated();

    expect($again->json('data.id'))->toBe($first->json('data.id'));

    pinnedDeploy($project, $team['owner'], ['commit_sha' => ROLLBACK_OLD_COMMIT], $headers)->assertStatus(409);
});

test('deploying a chosen commit leaves auto-deploy and its pause as they are', function (): void {
    pinnedGithubOnBranch(ROLLBACK_OLD_COMMIT, PINNED_UNDEPLOYED_COMMIT);
    ['team' => $team, 'project' => $project, 'old' => $old] = pinnedTwoVersions();

    // Finished, so the next deployment is not held by the running-deployment limit.
    rollbackSucceed(pinnedDeployment(pinnedDeploy($project, $team['owner'], ['commit_sha' => ROLLBACK_OLD_COMMIT])));
    expect($project->fresh()->auto_deploy)->toBeTrue()
        ->and($project->fresh()->auto_deploy_paused_at)->toBeNull();

    // Paused by a rollback, a chosen commit keeps the pause.
    rollbackSucceed(Deployment::query()->findOrFail(
        $this->actingAs($team['owner'], 'web')->postJson(rollbackUrl($project, $old))->assertCreated()->json('data.id'),
    ));
    $pausedAt = $project->fresh()->auto_deploy_paused_at;

    pinnedDeploy($project, $team['owner'], ['commit_sha' => PINNED_UNDEPLOYED_COMMIT])->assertCreated();

    expect($project->fresh()->auto_deploy)->toBeFalse()
        ->and($project->fresh()->auto_deploy_paused_at?->toIso8601String())->toBe($pausedAt?->toIso8601String());
});

test('a chosen commit is audited with who asked; the branch head is not', function (): void {
    pinnedGithub(pinnedCompare(ROLLBACK_OLD_COMMIT));
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();

    $deployment = pinnedDeployment(pinnedDeploy($project, $team['member'], ['commit_sha' => ROLLBACK_OLD_COMMIT]));
    rollbackSucceed($deployment);
    pinnedDeploy($project, $team['member'])->assertCreated();

    $event = AuditEvent::query()->where('action', CreateDeploymentAction::COMMIT_REQUESTED_AUDIT_ACTION)->sole();

    expect($event->actor_id)->toBe((string) $team['member']->id)
        ->and($event->subject_id)->toBe($deployment->id)
        ->and($event->metadata)->toBe([
            'project_id' => $project->id,
            'branch' => 'main',
            'commit_sha' => ROLLBACK_OLD_COMMIT,
            'build_mode' => 'reused',
        ]);
});

test('a chosen commit is marked pinned, so a monorepo push does not take it as current; the head is not', function (): void {
    pinnedGithubOnBranch(ROLLBACK_OLD_COMMIT);
    ['team' => $team, 'project' => $project, 'live' => $live] = pinnedTwoVersions();

    $chosen = pinnedDeployment(pinnedDeploy($project, $team['owner'], ['commit_sha' => ROLLBACK_OLD_COMMIT]));
    rollbackSucceed($chosen);
    $head = pinnedDeployment(pinnedDeploy($project, $team['owner']));

    expect($chosen->commit_pinned)->toBeTrue()
        ->and($chosen->runsPinnedCommit())->toBeTrue()
        ->and($head->commit_pinned)->toBeFalse()
        ->and($live->commit_pinned)->toBeFalse();
});

test('without commit_sha the branch head is deployed as before', function (): void {
    pinnedGithub(pinnedCompare(PINNED_UNDEPLOYED_COMMIT));
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();

    pinnedDeploy($project, $team['owner'], ['commit_sha' => null])
        ->assertCreated()
        ->assertJsonPath('data.commit_sha', PINNED_BRANCH_HEAD)
        ->assertJsonPath('data.trigger', DeploymentTrigger::Manual->value);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/compare/'));
});

// ─── Branch names and GitHub App access ──────────────────────────────────────

test('a stored branch Git would refuse is refused on branch before GitHub is asked', function (string $branch): void {
    Http::preventStrayRequests();
    ['team' => $team, 'project' => $project] = pinnedTwoVersions();
    // Saved before GitBranchName existed: no migration, refused where it would enter a URL path.
    Project::query()->whereKey($project->id)->update(['branch' => $branch]);

    test()->actingAs($team['owner'], 'web')
        ->postJson("/api/v1/app/projects/{$project->id}/deployments", ['branch' => $branch, 'commit_sha' => PINNED_UNDEPLOYED_COMMIT])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['branch' => 'tidak sah untuk Git']);

    Http::assertNothingSent();
})->with([
    'parent segment' => ['main/../../../user'],
    'dot segment' => ['a/./b'],
]);

/** A project of an active GitHub App installation, whose token is already cached. */
function pinnedInstallationProject(): Project
{
    $installation = GithubInstallation::query()->create([
        'github_installation_id' => 4242,
        'account_id' => 100,
        'account_login' => 'sakala',
        'account_type' => 'Organization',
        'repository_selection' => 'selected',
        'permissions' => ['contents' => 'read'],
        'status' => GithubInstallationStatus::Active,
    ]);
    Cache::put("github-app-installation-token:{$installation->id}", Crypt::encryptString('installation-token'), now()->addHour());

    return Project::factory()->create([
        'github_installation_id' => $installation->id,
        'github_repository_id' => 777,
        'repository_full_name' => 'sakala/private-app',
        'branch' => 'main',
    ]);
}

test('through the GitHub App, a 404 for a readable repository is an unknown commit', function (): void {
    Http::fake([
        'api.github.com/repos/sakala/private-app/compare/*' => Http::response(['message' => 'Not Found'], 404),
        'api.github.com/repos/sakala/private-app' => Http::response(['id' => 777, 'full_name' => 'sakala/private-app'], 200),
    ]);
    $project = pinnedInstallationProject();

    expect(fn () => app(GithubBranchService::class)->getCommitOnBranch($project, 'main', PINNED_UNDEPLOYED_COMMIT))
        ->toThrow(ValidationException::class);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer installation-token'));
});

test('through the GitHub App, a 404 for the repository too is lost access, 409 like a branch head', function (): void {
    Http::fake([
        'api.github.com/repos/sakala/private-app/compare/*' => Http::response(['message' => 'Not Found'], 404),
        'api.github.com/repos/sakala/private-app' => Http::response(['message' => 'Not Found'], 404),
    ]);
    $project = pinnedInstallationProject();

    try {
        app(GithubBranchService::class)->getCommitOnBranch($project, 'main', PINNED_UNDEPLOYED_COMMIT);
        $this->fail('Expected lost access to be reported.');
    } catch (HttpResponseException $exception) {
        expect($exception->getResponse()->status())->toBe(409);
    }
});
