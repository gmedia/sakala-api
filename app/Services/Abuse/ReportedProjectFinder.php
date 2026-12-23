<?php

declare(strict_types=1);

namespace App\Services\Abuse;

use App\Models\Project;
use App\Models\ProjectDomain;

/**
 * The project that serves a reported host: `<slug>.<project domain>`, or a
 * verified custom domain. Null for any other host, such as a bucket's, which
 * an admin matches by hand.
 */
final class ReportedProjectFinder
{
    public function find(string $host): ?Project
    {
        $suffix = '.'.strtolower(config()->string('sakala.project.default_domain'));

        if (str_ends_with($host, $suffix)) {
            return Project::query()->where('slug', substr($host, 0, -strlen($suffix)))->first(['id', 'workspace_id']);
        }

        return ProjectDomain::query()
            ->verified()
            ->where('hostname', $host)
            ->with('project:id,workspace_id')
            ->first(['id', 'project_id'])
            ?->project;
    }
}
