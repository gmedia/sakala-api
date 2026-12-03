<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use App\Exceptions\GitHub\GithubRateLimitedException;
use App\Exceptions\GitHub\GithubUnavailableException;
use App\Models\GithubInstallation;
use App\Models\Project;
use App\Models\User;
use App\Rules\GitBranchName;
use App\Support\GitHub\CommitMessage;
use App\Support\GitHub\RepositoryParser;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class GithubBranchService
{
    /**
     * GitHub compare statuses of `<branch>...<commit>` that mean the commit is
     * in the branch's history: the head itself, or one of its ancestors.
     */
    private const ON_BRANCH_COMPARE_STATUSES = ['identical', 'behind'];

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
     * @param  bool  $revalidate  Ask GitHub even within the cache window, because a
     *                            deployment right after a push must get that push.
     * @return array{sha: string, message: string}
     *
     * @throws GithubRateLimitedException when limited and no earlier head is cached
     * @throws ValidationException when the branch is missing or has no commits
     * @throws HttpResponseException when the GitHub App lost access
     * @throws GithubUnavailableException when GitHub fails
     */
    public function getBranchCommit(
        Project $project,
        string $branch,
        bool $revalidate = false,
    ): array {
        $installation = $project->github_installation_id === null ? null : $project->githubInstallation;
        if ($project->github_installation_id !== null && $installation === null) {
            $this->throwRepositoryAccessRemoved();
        }

        $commits = $installation === null
            ? $this->publicBranchCommits($project, $branch, $revalidate)
            : $this->installationBranchCommits($project, $installation, $branch);

        if (! is_array($commits) || $commits === []) {
            throw ValidationException::withMessages([
                'branch' => [
                    'Branch yang dipilih belum punya commit. Push minimal satu commit, lalu coba lagi.',
                ],
            ]);
        }

        return [
            'sha' => $commits[0]['sha'],
            // The subject line, read like a pushed commit's (`\r\n`, control characters, broken UTF-8).
            'message' => CommitMessage::subject((string) $commits[0]['commit']['message']) ?? '',
        ];
    }

    /**
     * A commit a member named, full or abbreviated, checked to be in the
     * history of `$branch`: GitHub compares the branch with it, and only
     * `identical` (the head) or `behind` (an ancestor) pass. That keeps out a
     * commit that exists in the repository but was never on the branch, such
     * as a pull request from a fork, which `git fetch` by SHA would still find.
     *
     * @return array{sha: string, message: string}
     *
     * @throws GithubRateLimitedException when limited and nothing is cached
     * @throws ValidationException on `commit_sha` when the commit is unknown or not on the branch, on `branch`
     *                             when the project's branch is no valid Git branch name
     * @throws HttpResponseException when the GitHub App lost access
     * @throws GithubUnavailableException when GitHub fails
     */
    public function getCommitOnBranch(Project $project, string $branch, string $commit): array
    {
        // A branch saved before GitBranchName could hold `..` or `.` segments, which must not reach the URL path.
        if (! GitBranchName::isValid($branch)) {
            throw ValidationException::withMessages([
                'branch' => ['Nama branch proyek ini tidak sah untuk Git, jadi commit-nya tidak bisa diperiksa. Ganti branch di Pengaturan proyek.'],
            ]);
        }

        $installation = $project->github_installation_id === null ? null : $project->githubInstallation;
        if ($project->github_installation_id !== null && $installation === null) {
            $this->throwRepositoryAccessRemoved();
        }

        $uri = "/repos/{$project->repository_full_name}/compare/".self::compareRef($branch)."...{$commit}";

        if ($installation === null) {
            if (! $this->publicRepositoryIsReadable((string) $project->repository_full_name)) {
                $this->throwBranchNotFound();
            }

            // Asked again every time, like a branch head: a force push can take a commit off the branch.
            $response = $this->publicReader->get($uri, [], GithubPublicReader::TTL_BRANCH_HEAD_SECONDS, revalidate: true);
            $status = $response->status;
            $json = $response->json;
        } else {
            $token = $this->installationTokens->for($installation);
            $raw = $this->githubClient->get($uri, $token);
            $status = $raw->status();
            $json = $raw->json();

            // GitHub answers 404 both for an unknown commit and for a repository the App can no longer
            // read. Only then is the repository asked for, to tell the two apart like a branch head does.
            if ($status === 404 && $this->githubClient->get("/repos/{$project->repository_full_name}", $token)->status() === 404) {
                $this->throwRepositoryAccessRemoved();
            }
        }

        // GitHub answers an unknown commit (or a branch gone meanwhile) with 404, and some malformed ones with 422.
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

        return [
            'sha' => strtolower($sha),
            'message' => CommitMessage::subject((string) ($json['merge_base_commit']['commit']['message'] ?? '')) ?? '',
        ];
    }

    /**
     * A branch name in a compare path: every character escaped except the `/` GitHub expects as is.
     * GitBranchName, checked before, keeps out `.` and `..` segments.
     */
    private static function compareRef(string $branch): string
    {
        return str_replace('%2F', '/', rawurlencode($branch));
    }

    private function publicBranchCommits(Project $project, string $branch, bool $revalidate): mixed
    {
        if (! $this->publicRepositoryIsReadable((string) $project->repository_full_name)) {
            $this->throwBranchNotFound();
        }

        $response = $this->publicReader->get(
            "/repos/{$project->repository_full_name}/commits",
            ['sha' => $branch, 'per_page' => 1],
            GithubPublicReader::TTL_BRANCH_HEAD_SECONDS,
            $revalidate,
        );

        if ($response->notFound()) {
            $this->throwBranchNotFound();
        }

        if ($response->failed()) {
            throw new GithubUnavailableException(
                'Sakala belum bisa mengambil commit terbaru dari GitHub. Coba lagi beberapa saat lagi.',
            );
        }

        return $response->json;
    }

    private function installationBranchCommits(Project $project, GithubInstallation $installation, string $branch): mixed
    {
        $response = $this->githubClient->get(
            "/repos/{$project->repository_full_name}/commits",
            $this->installationTokens->for($installation),
            [
                'sha' => $branch,
                'per_page' => 1,
            ]
        );

        if ($response->status() === 404) {
            $this->throwRepositoryAccessRemoved();
        }

        if ($response->failed()) {
            throw new GithubUnavailableException(
                'Sakala belum bisa mengambil commit terbaru dari GitHub. Coba lagi beberapa saat lagi.',
            );
        }

        return $response->json();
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

    private function throwRepositoryAccessRemoved(): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'GitHub App Sakala tidak lagi punya akses ke repository ini. Hubungkan ulang GitHub atau pilih repository lain.',
        ], 409));
    }
}
