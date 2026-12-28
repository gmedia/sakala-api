<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use App\Exceptions\GitHub\GithubRateLimitedException;
use App\Exceptions\GitHub\GithubUnavailableException;
use App\Models\Project;
use Illuminate\Http\Exceptions\HttpResponseException;
use LogicException;

/**
 * Whether one commit of a GitHub App project already contains another, asked
 * through GitHub's compare endpoint. Both are full SHAs, so nothing a person
 * typed reaches the URL.
 */
final class GithubCommitAncestry
{
    /** GitHub compare statuses of `<container>...<commit>` that mean `<commit>` is in the history of `<container>`. */
    private const CONTAINED_STATUSES = ['identical', 'behind'];

    public function __construct(
        private readonly GithubAPIClient $client,
        private readonly GithubInstallationTokenService $tokens,
    ) {}

    /**
     * False too when GitHub no longer knows one of the commits, which only
     * a force push does.
     *
     * @throws GithubRateLimitedException
     * @throws GithubUnavailableException when GitHub does not answer the question
     * @throws HttpResponseException when the installation is no longer active
     */
    public function contains(Project $project, string $containerSha, string $commitSha): bool
    {
        if ($containerSha === $commitSha) {
            return true;
        }

        $installation = $project->githubInstallation ?? throw new LogicException('Only a GitHub App project can be asked about.');
        $response = $this->client->get(
            "/repos/{$project->repository_full_name}/compare/{$containerSha}...{$commitSha}",
            $this->tokens->for($installation),
        );

        if (in_array($response->status(), [404, 422], true)) {
            return false;
        }

        $status = $response->json('status');

        if ($response->failed() || ! is_string($status)) {
            throw new GithubUnavailableException('Sakala belum bisa membandingkan commit di GitHub. Coba lagi beberapa saat lagi.');
        }

        return in_array($status, self::CONTAINED_STATUSES, true);
    }
}
