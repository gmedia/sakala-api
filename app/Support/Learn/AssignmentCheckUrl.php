<?php

declare(strict_types=1);

namespace App\Support\Learn;

use App\Models\Project;
use App\Support\Domains\ProjectDomainGenerator;
use Illuminate\Support\Uri;
use League\Uri\Contracts\UriException;
use LogicException;

/**
 * The URL an assignment check requests: the project's platform address
 * `<slug>.<SAKALA_PROJECT_DEFAULT_DOMAIN>`, with the scheme and port
 * Project::publicUrl() uses, plus the check path. Never a custom domain and
 * never input: the host is built here from the project's slug. After
 * assembly the URL is parsed again and refused unless its host and path are
 * exactly the ones put in, with no credentials, query, or fragment. The port
 * comes from configuration (a default port is normalised away by the
 * parser), so it is not compared.
 */
final class AssignmentCheckUrl
{
    public function __construct(private readonly ProjectDomainGenerator $domains) {}

    /** @throws LogicException when the path or the assembled URL is not one a check may request */
    public function for(Project $project, string $path): string
    {
        if (! AssignmentCheckPath::isValid($path)) {
            throw new LogicException('The assignment check path is not a safe path.');
        }

        $host = strtolower($this->domains->generate($project->slug));
        $scheme = (string) config('sakala.project.url_scheme', 'https');
        $port = config('sakala.project.url_port');
        $url = "{$scheme}://{$host}".(filled($port) ? ':'.(int) $port : '').$path;

        try {
            $uri = Uri::of($url)->getUri();
        } catch (UriException) {
            throw new LogicException('The assignment check URL cannot be parsed.');
        }

        $same = strtolower((string) $uri->getHost()) === $host
            && $uri->getUserInfo() === null
            && $uri->getQuery() === null
            && $uri->getFragment() === null
            && $uri->getPath() === $path;

        if (! $same) {
            throw new LogicException('The assignment check URL left the project host.');
        }

        return $url;
    }
}
