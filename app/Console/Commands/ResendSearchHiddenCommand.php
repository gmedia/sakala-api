<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Project;
use App\Services\Project\SearchHiddenRouteSync;
use App\Support\Database\TransactionRetry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tells the nodes about every project that is hidden from search engines.
 * Run once after agents gained `search-hidden`: a project hidden before that
 * may have a route that no deploy, sleep, or wake writes again soon, such as
 * a site served as files. Safe to repeat. See docs/API_CONVENTIONS.md.
 */
final class ResendSearchHiddenCommand extends Command
{
    protected $signature = 'projects:resend-search-hidden';

    protected $description = 'Send the search engine setting of every hidden project to its node again';

    public function handle(SearchHiddenRouteSync $routes): int
    {
        $sent = 0;

        foreach (Project::query()->where('search_hidden', true)->select('id')->lazyById() as $project) {
            $command = DB::transaction(function () use ($routes, $project) {
                $locked = Project::query()->lockForUpdate()->find($project->id);

                return $locked?->search_hidden === true ? $routes->sync($locked) : null;
            }, TransactionRetry::ATTEMPTS);

            $sent += $command === null ? 0 : 1;
        }

        $this->components->info("Sent {$sent} hidden project(s) to their nodes. Projects without a workload, or on an older agent, are left out.");

        return self::SUCCESS;
    }
}
