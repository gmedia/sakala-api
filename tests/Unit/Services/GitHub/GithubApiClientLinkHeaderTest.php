<?php

declare(strict_types=1);

use App\Services\GitHub\GithubAPIClient;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;

/** Characterization of the `Link` pagination check after moving to Guzzle's header parser. */
function linkResponse(?string $link): Response
{
    return new Response(new Psr7Response(200, $link === null ? [] : ['Link' => $link]));
}

test('a next page is read from the rel of an entry', function (?string $link, bool $hasNext): void {
    expect((new GithubAPIClient)->hasNextPage(linkResponse($link)))->toBe($hasNext);
})->with([
    'GitHub first page' => ['<https://api.github.com/repositories/1/branches?per_page=100&page=2>; rel="next", <https://api.github.com/repositories/1/branches?per_page=100&page=4>; rel="last"', true],
    'GitHub middle page' => ['<https://api.github.com/x?page=1>; rel="prev", <https://api.github.com/x?page=3>; rel="next", <https://api.github.com/x?page=1>; rel="first"', true],
    'GitHub last page' => ['<https://api.github.com/x?page=3>; rel="prev", <https://api.github.com/x?page=1>; rel="first"', false],
    'no header' => [null, false],
    'empty header' => ['', false],
    'unquoted rel' => ['<https://api.github.com/x?page=2>; rel=next', true],
    'upper case rel' => ['<https://api.github.com/x?page=2>; rel="Next"', true],
    'several relations' => ['<https://api.github.com/x?page=2>; rel="next last"', true],
    'next only inside a URL' => ['<https://api.github.com/x?rel="next">; rel="last"', false],
]);
