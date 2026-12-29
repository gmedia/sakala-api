<?php

declare(strict_types=1);

use App\Actions\Project\RequestProjectInspectionAction;
use App\Enums\GithubInstallationStatus;
use App\Enums\ProjectInspectionStatus;
use App\Exceptions\GitHub\GithubRateLimitedException;
use App\Exceptions\GitHub\GithubUnavailableException;
use App\Models\AgentCommand;
use App\Models\Deployment;
use App\Models\GithubInstallation;
use App\Models\Project;
use App\Services\GitHub\GithubBranchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

/*
 * The branch of a project is used only when it exists as a branch. The fake
 * below answers like GitHub did on 28 December 2026: `branches/` finds
 * branches only, follows a rename, and ignores one leading `refs/heads/`.
 */

const BRANCH_HEAD_REPOSITORY = 'sakala/app';
const BRANCH_HEAD_SHA = '1111111111111111111111111111111111111111';
const BRANCH_ANCESTOR_SHA = '2222222222222222222222222222222222222222';
const BRANCH_OUTSIDE_SHA = '3333333333333333333333333333333333333333';
const BRANCH_MISSING_MESSAGE = 'Branch yang dipilih tidak ditemukan di repository. Periksa nama branch-nya atau pilih branch lain.';

/**
 * @param  list<string>  $branches  Branches whose head is BRANCH_HEAD_SHA.
 * @param  array<string, string>  $renamed  Old branch name => its present name.
 */
function fakeBranchGithub(array $branches = ['main'], array $renamed = []): void
{
    $commit = fn (string $sha): array => ['sha' => $sha, 'commit' => ['message' => "feat: {$sha[0]}\n\nbody"]];
    $resolve = fn (string $name): ?string => match (true) {
        in_array($name, $branches, true) => BRANCH_HEAD_SHA,
        in_array($name, ['refs/pull/12/head', 'pull/12/head', BRANCH_OUTSIDE_SHA], true) => BRANCH_OUTSIDE_SHA,
        in_array($name, [BRANCH_HEAD_SHA, BRANCH_ANCESTOR_SHA], true) => $name,
        default => null,
    };
    $notFound = fn () => Http::response(['message' => 'Not Found'], 404);

    Http::fake(function (Request $request) use ($branches, $renamed, $commit, $resolve, $notFound) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $prefix = '/repos/'.BRANCH_HEAD_REPOSITORY;
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if ($path === $prefix) {
            return Http::response(['id' => 777, 'full_name' => BRANCH_HEAD_REPOSITORY, 'private' => false]);
        }

        if ($path === "{$prefix}/commits") {
            $sha = $resolve((string) ($query['sha'] ?? ''));

            return $sha === null ? $notFound() : Http::response([$commit($sha)]);
        }

        if (str_starts_with($path, "{$prefix}/branches/")) {
            $raw = substr($path, strlen("{$prefix}/branches/"));

            // `branches/{branch}/protection` is another endpoint; a slash of the name has to be escaped.
            if (preg_match('~^[^/]+/protection(/|$)~', $raw) === 1) {
                return Http::response(['message' => 'Requires authentication'], 401);
            }

            $name = rawurldecode($raw);
            $name = str_starts_with($name, 'refs/heads/') ? substr($name, strlen('refs/heads/')) : $name;
            $name = $renamed[$name] ?? $name;

            return in_array($name, $branches, true)
                ? Http::response(['name' => $name, 'commit' => $commit(BRANCH_HEAD_SHA)], 200, ['ETag' => '"head"'])
                : $notFound();
        }

        if (str_starts_with($path, "{$prefix}/compare/")) {
            [$base, $head] = explode('...', rawurldecode(substr($path, strlen("{$prefix}/compare/"))));
            $baseSha = $resolve($base);
            $known = array_values(array_filter(
                [BRANCH_HEAD_SHA, BRANCH_ANCESTOR_SHA, BRANCH_OUTSIDE_SHA],
                fn (string $sha): bool => str_starts_with($sha, $head),
            ))[0] ?? null;

            return match (true) {
                $baseSha === null || $known === null => $notFound(),
                $baseSha === $known => Http::response(['status' => 'identical', 'merge_base_commit' => $commit($known)]),
                $known === BRANCH_ANCESTOR_SHA => Http::response(['status' => 'behind', 'merge_base_commit' => $commit($known)]),
                default => Http::response(['status' => 'diverged', 'merge_base_commit' => $commit(BRANCH_ANCESTOR_SHA)]),
            };
        }

        return $notFound();
    });
}

function branchHeadProject(string $access, string $branch = 'main'): Project
{
    $installation = null;

    if ($access === 'app') {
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
    }

    return Project::factory()->create([
        'github_installation_id' => $installation?->id,
        'repository_full_name' => BRANCH_HEAD_REPOSITORY,
        'repository_url' => 'https://github.com/'.BRANCH_HEAD_REPOSITORY,
        'branch' => $branch,
    ]);
}

/** @return array<string, list<string>> */
function branchRefusal(Closure $read): array
{
    try {
        $read();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    test()->fail('Expected the branch to be refused.');
}

function sentPaths(): array
{
    return Http::recorded()->map(fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
}

dataset('access', ['public' => ['public'], 'GitHub App' => ['app']]);

dataset('not branches', [
    'a pull request reference' => ['refs/pull/12/head'],
    'its short form' => ['pull/12/head'],
    'a SHA outside the branches' => [BRANCH_OUTSIDE_SHA],
    'the SHA of a branch head' => [BRANCH_HEAD_SHA],
    'the full reference of a branch' => ['refs/heads/main'],
    'a missing branch' => ['gone'],
    'another letter case' => ['Main'],
]);

test('a name that is no branch has no head', function (string $access, string $name): void {
    fakeBranchGithub();
    $project = branchHeadProject($access, $name);

    expect(branchRefusal(fn () => app(GithubBranchService::class)->getBranchCommit($project, $name)))
        ->toBe(['branch' => [BRANCH_MISSING_MESSAGE]]);
})->with('access')->with('not branches');

test('a commit is not looked for on a name that is no branch', function (string $access, string $name): void {
    fakeBranchGithub();
    $project = branchHeadProject($access, $name);

    expect(branchRefusal(fn () => app(GithubBranchService::class)->getCommitOnBranch($project, $name, BRANCH_OUTSIDE_SHA)))
        ->toBe(['branch' => [BRANCH_MISSING_MESSAGE]]);
})->with('access')->with('not branches');

test('the old name of a renamed branch is not that branch', function (string $access): void {
    fakeBranchGithub(renamed: ['master' => 'main']);
    $project = branchHeadProject($access, 'master');

    expect(branchRefusal(fn () => app(GithubBranchService::class)->getBranchCommit($project, 'master')))
        ->toBe(['branch' => [BRANCH_MISSING_MESSAGE]]);
})->with('access');

test('a real branch keeps working whatever its name looks like', function (string $access, string $name): void {
    fakeBranchGithub([$name]);
    $project = branchHeadProject($access, $name);
    $service = app(GithubBranchService::class);

    expect($service->getBranchCommit($project, $name))->toBe(['sha' => BRANCH_HEAD_SHA, 'message' => 'feat: 1'])
        ->and($service->getCommitOnBranch($project, $name, BRANCH_ANCESTOR_SHA))->toBe(['sha' => BRANCH_ANCESTOR_SHA, 'message' => 'feat: 2']);
})->with('access')->with([
    'slashes' => ['feature/login/v2'],
    'the path of another endpoint' => ['feature/protection'],
    'a full reference as its name' => ['refs/heads/x'],
    'a hash' => ['fix/#141405'],
    'a percent sign' => ['diskon-50%25'],
    'an encoded slash as text' => ['a%2Fb'],
    'unicode' => ['fitur/beranda-ü-日本'],
    'plus, ampersand, and braces' => ['a+b&c={d}'],
    'a pull request reference' => ['refs/pull/12/head'],
    'its short form' => ['pull/12/head'],
    'short hexadecimal' => ['deadbeef'],
    'a full SHA' => [BRANCH_OUTSIDE_SHA],
]);

test('the head and its message come from one answer', function (string $access): void {
    fakeBranchGithub();
    $project = branchHeadProject($access);

    app(GithubBranchService::class)->getBranchCommit($project, 'main', revalidate: true);

    expect(sentPaths())->toBe(['/repos/sakala/app/branches/main']);
})->with('access');

test('a chosen commit is compared with the head that was read, not with the name', function (string $access): void {
    fakeBranchGithub();
    $project = branchHeadProject($access);
    $service = app(GithubBranchService::class);

    $service->getCommitOnBranch($project, 'main', BRANCH_ANCESTOR_SHA);
    expect(sentPaths())->toBe([
        '/repos/sakala/app/branches/main',
        '/repos/sakala/app/compare/'.BRANCH_HEAD_SHA.'...'.BRANCH_ANCESTOR_SHA,
    ]);

    expect(array_keys(branchRefusal(fn () => $service->getCommitOnBranch($project, 'main', BRANCH_OUTSIDE_SHA))))->toBe(['commit_sha'])
        ->and(array_keys(branchRefusal(fn () => $service->getCommitOnBranch($project, 'main', 'abcdef0'))))->toBe(['commit_sha']);
})->with('access');

test('the head itself, chosen by its full SHA, needs no comparison', function (string $access): void {
    fakeBranchGithub();
    $project = branchHeadProject($access);

    expect(app(GithubBranchService::class)->getCommitOnBranch($project, 'main', BRANCH_HEAD_SHA))
        ->toBe(['sha' => BRANCH_HEAD_SHA, 'message' => 'feat: 1'])
        ->and(sentPaths())->toBe(['/repos/sakala/app/branches/main']);
})->with('access');

test('a saved name git would refuse never reaches a GitHub path', function (string $access): void {
    fakeBranchGithub();
    $project = branchHeadProject($access, 'main/../../../user');

    expect(branchRefusal(fn () => app(GithubBranchService::class)->getBranchCommit($project, $project->branch))['branch'][0])
        ->toContain('Ganti branch di Pengaturan proyek');
    Http::assertNothingSent();
})->with('access');

test('a public head is revalidated with its ETag', function (): void {
    $answers = Http::fakeSequence('api.github.com/repos/sakala/app/branches/main')
        ->push(['name' => 'main', 'commit' => ['sha' => BRANCH_HEAD_SHA, 'commit' => ['message' => 'feat: head']]], 200, ['ETag' => '"v1"'])
        ->push(null, 304);
    $project = branchHeadProject('public');
    $service = app(GithubBranchService::class);

    $first = $service->getBranchCommit($project, 'main');

    // Within the cache window an inspection asks nothing; a deployment asks again.
    expect($service->getBranchCommit($project, 'main'))->toBe($first);
    Http::assertSentCount(1);

    expect($service->getBranchCommit($project, 'main', revalidate: true))->toBe($first)
        ->and($answers->isEmpty())->toBeTrue()
        ->and(Http::recorded()->last()[0]->header('If-None-Match'))->toBe(['"v1"']);
});

test('through the GitHub App, a missing branch, lost access, and a failing GitHub stay apart', function (int $repositoryStatus, string $exception): void {
    Http::fake([
        'api.github.com/repos/sakala/app/branches/*' => Http::response(['message' => 'Not Found'], 404),
        'api.github.com/repos/sakala/app' => Http::response(['id' => 777], $repositoryStatus),
    ]);
    $project = branchHeadProject('app');

    expect(fn () => app(GithubBranchService::class)->getBranchCommit($project, 'main'))->toThrow($exception);
})->with([
    'missing branch' => [200, ValidationException::class],
    'lost access' => [404, HttpResponseException::class],
    'repository cannot be read now' => [502, GithubUnavailableException::class],
]);

test('through the GitHub App, a limit while telling a missing branch from lost access is GitHub unavailable', function (): void {
    Http::fake([
        'api.github.com/repos/sakala/app/branches/*' => Http::response(['message' => 'Not Found'], 404),
        'api.github.com/repos/sakala/app' => Http::response(['message' => 'API rate limit exceeded'], 403, ['X-RateLimit-Remaining' => '0']),
    ]);
    $project = branchHeadProject('app');

    // Not a rate limit to the caller, which would then use the last deployed commit of the branch.
    expect(fn () => app(GithubBranchService::class)->getBranchCommit($project, 'main'))->toThrow(GithubUnavailableException::class);
});

test('GitHub failing, or answering something else than a branch, is not a missing branch', function (string $access, mixed $body, int $status): void {
    Http::fake(['api.github.com/*' => Http::response($body, $status)]);
    $project = branchHeadProject($access);

    expect(fn () => app(GithubBranchService::class)->getBranchCommit($project, 'main'))->toThrow(GithubUnavailableException::class);
})->with('access')->with([
    'server error' => [['message' => 'boom'], 500],
    'no JSON' => ['<html>', 200],
    'no commit' => [['name' => 'main'], 200],
]);

test('a rate limit stays a rate limit', function (string $access): void {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'API rate limit exceeded'], 403, ['X-RateLimit-Remaining' => '0'])]);
    $project = branchHeadProject($access);

    expect(fn () => app(GithubBranchService::class)->getBranchCommit($project, 'main'))->toThrow(GithubRateLimitedException::class);
})->with('access');

test('a project saved with such a name is told to choose a branch, and nothing is deployed', function (string $name, array $body): void {
    fakeBranchGithub();
    $project = branchHeadProject('public', $name);

    $this->actingAs($project->user, 'web')
        ->postJson("/api/v1/app/projects/{$project->id}/deployments", ['branch' => $name, ...$body])
        ->assertUnprocessable()
        ->assertJsonPath('errors.branch.0', BRANCH_MISSING_MESSAGE);

    expect(Deployment::query()->count())->toBe(0);
})->with([
    'reference' => ['refs/pull/12/head'],
    'SHA' => [BRANCH_OUTSIDE_SHA],
])->with([
    'head' => [[]],
    'chosen commit' => [['commit_sha' => BRANCH_OUTSIDE_SHA]],
]);

test('an inspection of such a name is unavailable with branch_not_found', function (string $access): void {
    fakeBranchGithub();
    $project = branchHeadProject($access, 'refs/pull/12/head');

    expect(app(RequestProjectInspectionAction::class)->handle($project))->toBeNull()
        ->and($project->fresh()->inspection_status)->toBe(ProjectInspectionStatus::Unavailable)
        ->and($project->fresh()->inspection_error_code)->toBe('branch_not_found')
        ->and(AgentCommand::query()->count())->toBe(0);
})->with('access');
