<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use App\Exceptions\GitHub\GithubRateLimitedException;
use App\Exceptions\GitHub\GithubUnavailableException;
use App\Models\Project;
use App\Models\User;
use App\Rules\GitBranchName;
use App\Support\GitHub\CommitMessage;
use App\Support\GitHub\RepositoryParser;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use SensitiveParameter;

final class GithubBranchService
{
    /**
     * GitHub compare statuses of `<branch>...<commit>` that mean the commit is
     * in the branch's history: the head itself, or one of its ancestors.
     */
    private const ON_BRANCH_COMPARE_STATUSES = ['identical', 'behind'];

    private const BRANCH_REF_PREFIX = 'refs/heads/';

    public function __construct(
        private readonly GithubAPIClient $githubClient,
        private readonly GithubInstallationTokenService $installationTokens,
        private readonly RepositoryParser $repositoryParser,
        private readonly GithubPublicReader $publicReader,
    ) {}

    /**
     * Anonymous GitHub requests cannot see private repositories, but the server
     * token might. Nothing about a private repository may reach a user through
     * the public flow, so it reads as not found.
     */
    private function publicRepositoryIsReadable(string $repositoryFullName): bool
    {
        if (! $this->publicReader->authenticated()) {
            return true;
        }

        $repository = $this->publicReader->get(
            "/repos/{$repositoryFullName}",
            [],
            GithubPublicReader::TTL_REPOSITORY_SECONDS,
        );

        return ! $repository->notFound()
            && is_array($repository->json)
            && ($repository->json['private'] ?? true) === false;
    }

    private function parseRepository(string $url): string
    {
        try {
            return $this->repositoryParser
                ->parse($url)
                ->repository_full_name;
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'repository_url' => [
                    'URL repository harus berupa URL GitHub, misalnya https://github.com/pemilik/nama-repo.',
                ],
            ]);
        }
    }

    /**
     * Get branches from a GitHub repository URL.
     *
     * Supports:
     * - Public repository without GitHub OAuth.
     * - Private repository when the user has connected GitHub.
     *
     * @return list<string>
     */
    public function getBranches(
        User $user,
        string $repositoryUrl,
    ): array {
        $repositoryFullName = $this->parseRepository($repositoryUrl);

        if (! $this->publicRepositoryIsReadable($repositoryFullName)) {
            $this->throwRepositoryNotFound();
        }

        $result = [];
        $page = 1;

        do {
            $response = $this->publicReader->get(
                "/repos/{$repositoryFullName}/branches",
                ['page' => $page, 'per_page' => 100],
                GithubPublicReader::TTL_BRANCHES_SECONDS,
            );

            if ($response->notFound()) {
                $this->throwRepositoryNotFound();
            }

            if ($response->failed()) {
                throw new GithubUnavailableException(
                    'Sakala belum bisa mengambil daftar branch dari GitHub. Coba lagi beberapa saat lagi.',
                );
            }

            $branches = $response->json;

            if (! is_array($branches)) {
                throw new GithubUnavailableException(
                    'Jawaban GitHub soal daftar branch tidak bisa dibaca. Coba lagi beberapa saat lagi.',
                );
            }

            /** @var array<int, array{name: string}> $branches */
            foreach ($branches as $branch) {
                $result[] = $branch['name'];
            }

            $page++;
        } while ($response->hasNextPage);

        return $result;
    }

    /**
     * The head of `$branch`, only when a branch of exactly that name exists.
     *
     * @param  bool  $revalidate  Ask GitHub even within the cache window, because a
     *                            deployment right after a push must get that push.
     * @return array{sha: string, message: string}
     *
     * @throws GithubRateLimitedException when limited and no earlier head is cached
     * @throws ValidationException on `branch` when the branch is missing or its name is not valid
     * @throws HttpResponseException when the GitHub App lost access
     * @throws GithubUnavailableException when GitHub fails
     */
    public function getBranchCommit(
        Project $project,
        string $branch,
        bool $revalidate = false,
    ): array {
        $this->ensureValidBranchName($branch);

        return $this->branchHead($project, $this->installationToken($project), $branch, $revalidate);
    }

    /**
     * A commit a member named, full or abbreviated, checked to be in the
     * history of `$branch`: GitHub compares the branch's head with it, and
     * only `identical` (the head) or `behind` (an ancestor) pass. That keeps
     * out a commit that exists in the repository but was never on the branch,
     * such as a pull request from a fork, which `git fetch` by SHA would
     * still find. The comparison starts from the SHA of the head just read.
     *
     * @return array{sha: string, message: string}
     *
     * @throws GithubRateLimitedException when limited and nothing is cached
     * @throws ValidationException on `commit_sha` when the commit is unknown or not on the branch, on `branch`
     *                             when the branch is missing or its name is not valid
     * @throws HttpResponseException when the GitHub App lost access
     * @throws GithubUnavailableException when GitHub fails
     */
    public function getCommitOnBranch(Project $project, string $branch, string $commit): array
    {
        $this->ensureValidBranchName($branch);

        $token = $this->installationToken($project);
        // Asked again every time: a force push can take a commit off the branch.
        $head = $this->branchHead($project, $token, $branch, revalidate: true);

        if (strtolower($commit) === $head['sha']) {
            return $head;
        }

        // Between two fixed commits the answer does not change, so a cached one is as good as a new one.
        [$status, $json] = $this->read(
            "/repos/{$project->repository_full_name}/compare/{$head['sha']}...{$commit}",
            $token,
            revalidate: false,
        );

        // GitHub answers an unknown commit with 404, and some malformed ones with 422. The repository
        // itself was readable a moment ago, when the head was read.
        if (in_array($status, [404, 422], true)) {
            throw ValidationException::withMessages([
                'commit_sha' => ["Commit {$commit} tidak ditemukan di repository. Periksa lagi SHA-nya."],
            ]);
        }

        if ($status >= 400 || ! is_array($json)) {
            throw new GithubUnavailableException(
                'Sakala belum bisa memeriksa commit itu di GitHub. Coba lagi beberapa saat lagi.',
            );
        }

        $onBranch = in_array($json['status'] ?? null, self::ON_BRANCH_COMPARE_STATUSES, true);
        // When the commit is on the branch, it is the merge base itself.
        $sha = $json['merge_base_commit']['sha'] ?? null;

        if (! $onBranch || ! is_string($sha) || ! str_starts_with(strtolower($sha), strtolower($commit))) {
            throw ValidationException::withMessages([
                'commit_sha' => ["Commit {$commit} bukan bagian dari branch {$branch}. Pilih commit dari riwayat branch itu."],
            ]);
        }

        return $this->commit($sha, $json['merge_base_commit']['commit']['message'] ?? null);
    }

    /**
     * Name, SHA, and message come from one answer, so nothing can change
     * between the check and the read. `branches/{branch}` finds branches
     * only, but it follows a rename to the new name and ignores a leading
     * `refs/heads/`, so the name it answers with has to be the one asked for.
     *
     * @return array{sha: string, message: string}
     */
    private function branchHead(Project $project, #[SensitiveParameter] ?string $token, string $branch, bool $revalidate): array
    {
        $repositoryUri = "/repos/{$project->repository_full_name}";

        if ($token === null && ! $this->publicRepositoryIsReadable((string) $project->repository_full_name)) {
            $this->throwBranchNotFound();
        }

        [$status, $json] = $this->read("{$repositoryUri}/branches/".self::branchPathSegment($branch), $token, $revalidate);

        // GitHub answers 404 both for a missing branch and for a repository the App can no longer
        // read. Only then is the repository asked for, to tell the two apart.
        if ($status === 404 && $token !== null) {
            try {
                $repositoryStatus = $this->githubClient->get($repositoryUri, $token)->status();
            } catch (GithubRateLimitedException) {
                // The branch was not found, so the caller must not fall back to its last known commit.
                $this->throwBranchHeadUnavailable();
            }

            if ($repositoryStatus === 404) {
                $this->throwRepositoryAccessRemoved();
            }

            if ($repositoryStatus >= 400) {
                $this->throwBranchHeadUnavailable();
            }
        }

        if ($status === 404) {
            $this->throwBranchNotFound();
        }

        $name = $json['name'] ?? null;
        $sha = $json['commit']['sha'] ?? null;

        if ($status >= 400 || ! is_string($name) || ! is_string($sha)) {
            $this->throwBranchHeadUnavailable();
        }

        if ($name !== $branch) {
            $this->throwBranchNotFound();
        }

        return $this->commit($sha, $json['commit']['commit']['message'] ?? null);
    }

    /** @return array{sha: string, message: string} */
    private function commit(string $sha, mixed $message): array
    {
        return [
            'sha' => strtolower($sha),
            // The subject line, read like a pushed commit's (`\r\n`, control characters, broken UTF-8).
            'message' => CommitMessage::subject(is_string($message) ? $message : '') ?? '',
        ];
    }

    /**
     * With the GitHub App's token when the project has one, else through the shared public cache.
     *
     * @return array{int, mixed}
     */
    private function read(string $uri, #[SensitiveParameter] ?string $token, bool $revalidate): array
    {
        if ($token !== null) {
            $response = $this->githubClient->get($uri, $token);

            return [$response->status(), $response->json()];
        }

        $response = $this->publicReader->get($uri, [], GithubPublicReader::TTL_BRANCH_HEAD_SECONDS, $revalidate);

        return [$response->status, $response->json];
    }

    /** The token of the project's GitHub App installation, or null for a public repository. */
    private function installationToken(Project $project): ?string
    {
        if ($project->github_installation_id === null) {
            return null;
        }

        $installation = $project->githubInstallation;

        if ($installation === null) {
            $this->throwRepositoryAccessRemoved();
        }

        return $this->installationTokens->for($installation);
    }

    /** A branch saved before GitBranchName could hold `..` or `.` segments, which must not reach the URL path. */
    private function ensureValidBranchName(string $branch): void
    {
        if (! GitBranchName::isValid($branch)) {
            throw ValidationException::withMessages([
                'branch' => ['Nama branch proyek ini tidak sah untuk Git, jadi commit-nya tidak bisa diperiksa. Ganti branch di Pengaturan proyek.'],
            ]);
        }
    }

    /**
     * A branch name as one path segment. Its `/` is escaped too: `branches/a/protection` is another
     * endpoint than the branch `a/protection`. GitHub drops one leading `refs/heads/`, so a name that
     * starts with it itself gets another.
     */
    private static function branchPathSegment(string $branch): string
    {
        return rawurlencode(str_starts_with($branch, self::BRANCH_REF_PREFIX) ? self::BRANCH_REF_PREFIX.$branch : $branch);
    }

    private function throwRepositoryNotFound(): never
    {
        throw ValidationException::withMessages([
            'repository_url' => [
                'Repository tidak ditemukan atau tidak bisa diakses Sakala. Periksa lagi URL-nya dan pastikan repository bersifat publik.',
            ],
        ]);
    }

    private function throwBranchNotFound(): never
    {
        throw ValidationException::withMessages([
            'branch' => [
                'Branch yang dipilih tidak ditemukan di repository. Periksa nama branch-nya atau pilih branch lain.',
            ],
        ]);
    }

    private function throwBranchHeadUnavailable(): never
    {
        throw new GithubUnavailableException(
            'Sakala belum bisa mengambil commit terbaru dari GitHub. Coba lagi beberapa saat lagi.',
        );
    }

    private function throwRepositoryAccessRemoved(): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'GitHub App Sakala tidak lagi punya akses ke repository ini. Hubungkan ulang GitHub atau pilih repository lain.',
        ], 409));
    }
}
