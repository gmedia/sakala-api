<?php

declare(strict_types=1);

use App\Actions\Deployment\TransitionDeploymentAction;
use App\Enums\DeploymentStatus;
use App\Enums\GithubInstallationStatus;
use App\Models\Deployment;
use App\Models\GithubInstallation;
use App\Models\OAuthAccount;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const QUEUE_REPOSITORY_ID = 777;
const QUEUE_INSTALLATION_ID = 4242;
const QUEUE_WEBHOOK_SECRET = 'webhook-secret';

/** A 40-character SHA that is easy to tell apart: queueSha(1), queueSha(2), ... */
function queueSha(int $number): string
{
    return str_pad(dechex($number), 40, 'a', STR_PAD_LEFT);
}

/**
 * GitHub with one repository, whose branch `main` a test pushes to. Answers
 * the branch head and compare requests from `$branch`, oldest commit first;
 * a commit that is not in it was forced off the branch.
 */
final class QueueGithub
{
    /** @var list<string> */
    public array $branch = [];

    /**
     * Commits in one line of history that GitHub still knows, also those a
     * force push took off the branch; null: only the branch itself.
     *
     * @var list<string>|null
     */
    public ?array $known = null;

    public bool $branchDeleted = false;

    /** Answers every request with this status when set. */
    public ?int $outage = null;

    /** @var list<string> */
    public array $asked = [];

    /** @var (Closure(): void)|null Runs once, while GitHub is asked: something else happens meanwhile. */
    public ?Closure $meanwhile = null;

    public static function fake(): self
    {
        $github = new self;
        config()->set('services.github_app.webhook_secret', QUEUE_WEBHOOK_SECRET);
        Http::preventStrayRequests();
        Http::fake(['api.github.com/*' => fn (Request $request) => $github->answer((string) parse_url($request->url(), PHP_URL_PATH))]);

        return $github;
    }

    private function answer(string $path): mixed
    {
        if ($path === '/repositories/'.QUEUE_REPOSITORY_ID) {
            return Http::response(['id' => QUEUE_REPOSITORY_ID]);
        }

        $this->asked[] = $path;
        $meanwhile = $this->meanwhile;
        $this->meanwhile = null;
        $meanwhile?->__invoke();

        if ($this->outage !== null) {
            return Http::response([], $this->outage);
        }

        if (preg_match('#/compare/(.+)\.\.\.([0-9a-f]{40})$#', $path, $match) === 1) {
            return $this->compare($match[1], $match[2]);
        }

        if (str_ends_with($path, '/branches/main')) {
            return $this->branchDeleted
                ? Http::response(['message' => 'Branch not found'], 404)
                : Http::response(['name' => 'main', 'commit' => ['sha' => end($this->branch), 'commit' => ['message' => 'kepala']]]);
        }

        return Http::response(['id' => QUEUE_REPOSITORY_ID, 'private' => true]);
    }

    private function compare(string $container, string $commit): mixed
    {
        if ($container === 'main') {
            if ($this->branchDeleted) {
                return Http::response(['message' => 'Not Found'], 404);
            }

            $container = (string) end($this->branch);
        }

        $known = $this->known ?? $this->branch;
        $from = array_search($container, $known, true);
        $to = array_search($commit, $known, true);
        $status = match (true) {
            $container === $commit => 'identical',
            $from === false || $to === false => 'diverged',
            $to < $from => 'behind',
            default => 'ahead',
        };

        return Http::response([
            'status' => $status,
            'merge_base_commit' => ['sha' => $status === 'behind' || $status === 'identical' ? $commit : $container, 'commit' => ['message' => 'dasar']],
        ]);
    }
}

function queueInstallation(): GithubInstallation
{
    $installation = GithubInstallation::query()->firstOrCreate(['github_installation_id' => QUEUE_INSTALLATION_ID], [
        'account_id' => 100,
        'account_login' => 'sakala',
        'account_type' => 'Organization',
        'repository_selection' => 'selected',
        'permissions' => ['contents' => 'read'],
        'status' => GithubInstallationStatus::Active,
    ]);
    Cache::put("github-app-installation-token:{$installation->id}", Crypt::encryptString('installation-token'), now()->addDay());

    return $installation;
}

/** An auto-deploy project of a team on the repository, whose access rests on the organisation's installation. */
function queueProject(Workspace $team, User $creator, array $attributes = []): Project
{
    $installation = queueInstallation();
    $installation->users()->syncWithoutDetaching([$creator->id => ['last_verified_at' => now()]]);

    if (! $creator->oauthAccounts()->where('provider', 'github')->exists()) {
        OAuthAccount::factory()->for($creator)->create(['provider' => 'github', 'access_token' => 'creator-token']);
    }

    return Project::factory()->inWorkspace($team, $creator)->create([
        'github_installation_id' => $installation->id,
        'github_repository_id' => QUEUE_REPOSITORY_ID,
        'repository_full_name' => 'sakala/app',
        'branch' => 'main',
        'auto_deploy' => true,
        ...$attributes,
    ]);
}

/** A push of `$after` to main, as GitHub delivers it; `$payload` overrides any part. */
function queuePush(object $test, string $after, array $payload = [], ?string $delivery = null): TestResponse
{
    $body = json_encode([
        'ref' => 'refs/heads/main',
        'after' => $after,
        'deleted' => false,
        'installation' => ['id' => QUEUE_INSTALLATION_ID],
        'head_commit' => ['message' => 'feat: '.substr($after, -4)],
        'pusher' => ['name' => 'hasan'],
        ...$payload,
        'repository' => ['id' => QUEUE_REPOSITORY_ID, ...($payload['repository'] ?? [])],
    ], JSON_THROW_ON_ERROR);

    return $test->call('POST', route('api.v1.webhooks.github'), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_GITHUB_DELIVERY' => $delivery ?? (string) Str::uuid(),
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, QUEUE_WEBHOOK_SECRET),
    ], $body);
}

/** The deployment that takes the slot of the project. */
function runningDeployment(Project $project, string $commit, array $attributes = []): Deployment
{
    return Deployment::factory()->for($project)->create([
        'status' => DeploymentStatus::Building,
        'sequence' => (int) $project->deployments()->max('sequence') + 1,
        'branch' => 'main',
        'commit_sha' => $commit,
        // Outside the hour of the build rate limit unless a test wants it in.
        'created_at' => CarbonImmutable::now()->subHours(2),
        ...$attributes,
    ]);
}

function endDeployment(Deployment $deployment, DeploymentStatus $status = DeploymentStatus::Succeeded): void
{
    app(TransitionDeploymentAction::class)->handle($deployment, $status);
}
