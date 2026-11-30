<?php

declare(strict_types=1);

namespace App\Support\GitHub;

use App\Data\Project\ParsedRepositoryData;
use App\Enums\RepositoryUrlError;
use App\Exceptions\GitHub\InvalidRepositoryUrlException;
use Illuminate\Support\Uri;
use League\Uri\Contracts\UriException;

/**
 * What people paste as a repository address is rarely the bare one: a branch
 * or file page, the Code button (`.git`, or SSH), `owner/repo`, or no scheme.
 * Each names one GitHub repository and is stored as one canonical address,
 * `https://github.com/owner/repo`. The Console accepts exactly the same
 * forms (src/lib/features/projects/validation/repositoryUrl.ts); the shared
 * fixture tests/Fixtures/contracts/github-repository-urls.json pins both.
 *
 * Parsed with Laravel's Uri (league/uri), which resolves dot segments and
 * default ports like the browser's URL parser the Console uses.
 */
final class RepositoryParser
{
    public const HOST = 'github.com';

    public const EXAMPLE = 'https://github.com/pemilik/nama-repo';

    /** GitHub's rules: owners up to 39 letters, digits, or hyphens, not starting with a hyphen. */
    private const OWNER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9-]{0,38}$/';

    /** Repository names up to 100 letters, digits, `.`, `_`, or `-` (and never only dots). */
    private const NAME_PATTERN = '/^[A-Za-z0-9._-]{1,100}$/';

    private const ONLY_DOTS = '/^\.+$/';

    private const SSH_PREFIX = '~^(?:ssh://)?git@github\.com[:/]~i';

    private const SCHEME = '~^[a-z][a-z0-9+.-]*://~i';

    private const WEB_SCHEMES = ['http', 'https'];

    private const GIT_SUFFIX = '/\.git$/i';

    /** `owner/repo` on its own, the way GitHub writes it in titles and READMEs. */
    private const SHORTHAND = '~^([^/\s:.]+)/([^/\s]+?)/?$~';

    /** `/owner/repo/tree/<branch>`: the page GitHub shows for a branch. */
    private const BRANCH_PAGE_SEGMENT = 'tree';

    /** A branch name from the URL is only a hint; one git would refuse is dropped. */
    private const BRANCH_PATTERN = '#^(?!/)(?!-)(?!.*(?:\.\.|//|@\{|\.lock$|[/.]$))[^\x00-\x20\x7F~^:?*\[\\\\]{1,255}$#';

    /** @throws InvalidRepositoryUrlException */
    public function parse(string $url): ParsedRepositoryData
    {
        $input = trim($url);

        if ($input === '') {
            throw new InvalidRepositoryUrlException(RepositoryUrlError::Required);
        }

        if (preg_match(self::SHORTHAND, $input, $shorthand) === 1) {
            $input = self::HOST.'/'.$shorthand[1].'/'.$shorthand[2];
        }

        $uri = $this->parseLoosely($input);

        if (! in_array(strtolower($uri->scheme() ?? ''), self::WEB_SCHEMES, true)) {
            throw new InvalidRepositoryUrlException(RepositoryUrlError::Unreadable);
        }

        $rawHost = $uri->host() ?? '';

        // league/uri percent-encodes what the browser refuses in a host (a space).
        if (str_contains($rawHost, '%')) {
            throw new InvalidRepositoryUrlException(RepositoryUrlError::Unreadable);
        }

        $host = (string) preg_replace('/^www\./', '', strtolower($rawHost));

        if ($host !== self::HOST) {
            throw new InvalidRepositoryUrlException(RepositoryUrlError::NotGithub);
        }

        if ($uri->user() !== null) {
            throw new InvalidRepositoryUrlException(RepositoryUrlError::Credentials);
        }

        if ($uri->port() !== null) {
            throw new InvalidRepositoryUrlException(RepositoryUrlError::Unreadable);
        }

        // Anything after owner/repo (tree/<branch>, blob/<path>, a query, a
        // hash) points inside the same repository.
        $segments = array_values(array_filter(
            explode('/', $uri->getUri()->normalize()->getPath()),
            fn (string $segment): bool => $segment !== '',
        ));
        [$owner, $rawName] = [$segments[0] ?? null, $segments[1] ?? null];

        if ($owner === null || $rawName === null) {
            throw new InvalidRepositoryUrlException(RepositoryUrlError::MissingRepository);
        }

        $name = (string) preg_replace(self::GIT_SUFFIX, '', $rawName);

        if (preg_match(self::OWNER_PATTERN, $owner) !== 1
            || preg_match(self::NAME_PATTERN, $name) !== 1
            || preg_match(self::ONLY_DOTS, $name) === 1) {
            throw new InvalidRepositoryUrlException(RepositoryUrlError::Unreadable);
        }

        $fullName = "{$owner}/{$name}";

        return new ParsedRepositoryData(
            repository_provider: 'github',
            repository_full_name: $fullName,
            repository_url: 'https://'.self::HOST.'/'.$fullName,
            branch: $this->branch(array_slice($segments, 2)),
        );
    }

    private function parseLoosely(string $input): Uri
    {
        $candidate = match (true) {
            preg_match(self::SSH_PREFIX, $input) === 1 => (string) preg_replace(self::SSH_PREFIX, 'https://'.self::HOST.'/', $input),
            preg_match(self::SCHEME, $input) === 1 => $input,
            default => 'https://'.$input,
        };

        try {
            return Uri::of($candidate);
        } catch (UriException) {
            throw new InvalidRepositoryUrlException(RepositoryUrlError::Unreadable);
        }
    }

    /**
     * The branch of a `tree/<branch>` page: everything after `tree`, as GitHub
     * links a branch. A folder inside a branch reads as part of the name, so a
     * caller only uses it when no branch was chosen.
     *
     * @param  list<string>  $rest  Path segments after owner/repo.
     */
    private function branch(array $rest): ?string
    {
        if (($rest[0] ?? null) !== self::BRANCH_PAGE_SEGMENT || count($rest) < 2) {
            return null;
        }

        $branch = implode('/', array_map(rawurldecode(...), array_slice($rest, 1)));

        return preg_match(self::BRANCH_PATTERN, $branch) === 1 ? $branch : null;
    }
}
