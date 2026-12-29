<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** What GitHub answers for `GET /repos/{owner}/{repo}/branches/{branch}`, the fields the API reads. */
function githubBranchBody(string $sha, string $message, string $name = 'main'): array
{
    return ['name' => $name, 'commit' => ['sha' => $sha, 'commit' => ['message' => $message]]];
}

/**
 * A stub for the `branches/{branch}` endpoint where every branch asked for
 * exists with this head. Tests about which names are branches fake GitHub
 * themselves (GithubBranchHeadTest).
 *
 * @return Closure(Request): PromiseInterface
 */
function githubBranchHead(string $sha, string $message): Closure
{
    return function (Request $request) use ($sha, $message): PromiseInterface {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $name = rawurldecode(explode('/branches/', $path, 2)[1]);

        return Http::response(githubBranchBody($sha, $message, $name));
    };
}
