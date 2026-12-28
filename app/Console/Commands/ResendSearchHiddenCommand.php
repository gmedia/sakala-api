<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Project;
use App\Services\Project\SearchHiddenRouteSync;
use App\Support\Database\TransactionRetry;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tells the nodes about projects that are hidden from search engines. Run
 * once after agents gained `search-hidden`: a project hidden before that may
 * have a route that no deploy, sleep, or wake writes again soon, such as a
 * site served as files. One project per node every BULK_SPACING_SECONDS.
 * Safe to repeat: a route that is already right is not written, and the
 * router not reloaded. See docs/API_CONVENTIONS.md.
 */
final class ResendSearchHiddenCommand extends Command
{
    protected $signature = 'projects:resend-search-hidden
                            {--all : Also the projects that are not hidden}
                            {--project=* : Only these projects, hidden or not, by ID or slug (repeatable)}';

    protected $description = 'Send the search engine setting of hidden projects to their nodes again';

    public function handle(SearchHiddenRouteSync $routes): int
    {
        /** @var list<string> $only */
        $only = array_values((array) $this->option('project'));

        // An empty value, say of an unset shell variable, must not mean every project.
        if (in_array('', array_map(trim(...), $only), true)) {
            $this->components->error('--project needs an ID or a slug. Nothing was sent.');

            return self::INVALID;
        }

        $projects = Project::query()
            ->when($only !== [], fn (Builder $query) => $query->where(fn (Builder $named) => $named
                ->whereIn('slug', $only)
                ->orWhereIn('id', array_values(array_filter($only, Str::isUuid(...))))))
            ->when($only === [] && ! $this->option('all'), fn (Builder $query) => $query->where('search_hidden', true));

        if ($only !== [] && $projects->clone()->count() < count(array_unique($only))) {
            $this->components->error('Not every --project names an existing project. Nothing was sent.');

            return self::FAILURE;
        }

        /** @var array<string, int> $perNode */
        $perNode = [];

        foreach ($projects->select('id')->lazyById() as $project) {
            DB::transaction(function () use ($routes, $project, &$perNode): void {
                $locked = Project::query()->lockForUpdate()->find($project->id);
                $node = $locked === null ? null : $routes->updatableNode($locked);

                if ($locked === null || $node === null) {
                    return;
                }

                $turn = $perNode[$node->id] ?? 0;
                $routes->sync($locked, delaySeconds: $turn * SearchHiddenRouteSync::BULK_SPACING_SECONDS);
                $perNode[$node->id] = $turn + 1;
            }, TransactionRetry::ATTEMPTS);
        }

        $sent = array_sum($perNode);
        $minutes = $perNode === [] ? 0 : (int) ceil(max($perNode) * SearchHiddenRouteSync::BULK_SPACING_SECONDS / 60);
        $this->components->info("Sent {$sent} project(s) to their nodes, one per node every ".SearchHiddenRouteSync::BULK_SPACING_SECONDS." seconds: about {$minutes} minute(s). Projects without a workload, or on an older agent, are left out.");

        return self::SUCCESS;
    }
}
