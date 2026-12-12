<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Project\ServeStaticFilesAction;
use App\Data\Project\StaticFilesCandidateData;
use App\Support\Runtime\RuntimeFeatures;
use Illuminate\Console\Command;

/**
 * Redeploys live static sites that still run as containers, reusing the live
 * image, so a node with `static-files` serves them from its router without a
 * container (ServeStaticFilesAction). Lists only with --dry-run; changes only
 * with --force. See docs/CONFIGURATION.md, "Situs statis tanpa container".
 */
final class ServeStaticFilesCommand extends Command
{
    protected $signature = 'projects:serve-static-files
                            {--dry-run : List the projects that would be redeployed; change nothing}
                            {--force : Redeploy them}
                            {--project=* : Only these projects, by ID or slug (repeatable)}';

    protected $description = 'Redeploy live static sites so their node serves them without a container';

    public function handle(ServeStaticFilesAction $action): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        if ($dryRun === $force) {
            $this->components->error('Pass exactly one of --dry-run or --force.');

            return self::INVALID;
        }

        if (! RuntimeFeatures::staticFilesEnabled()) {
            $this->components->error('SAKALA_STATIC_FILES_ENABLED is off, so a redeploy would run a container again. Turn it on first. Nothing changed.');

            return self::FAILURE;
        }

        /** @var list<string> $only */
        $only = array_values(array_filter((array) $this->option('project'), static fn (mixed $value): bool => is_string($value) && $value !== ''));
        $candidates = $action->candidates($only);

        if ($candidates === []) {
            $this->components->info('No live static site runs as a container on a node with static-files. Nothing to do.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->components->info('[DRY RUN] '.count($candidates).' project(s) would be redeployed:');
            $this->table(['Project', 'Slug', 'Live deployment', 'Image'], array_map(static fn (StaticFilesCandidateData $candidate): array => [
                $candidate->project->id,
                $candidate->project->slug,
                $candidate->liveDeployment->id,
                $candidate->reusesImage ? 'reused' : 'built again',
            ], $candidates));
            $this->line('  Nothing changed. Run again with --force to redeploy them.');

            return self::SUCCESS;
        }

        $results = $action->redeploy($candidates);

        $this->table(['Project', 'Slug', 'Deployment', 'Skipped'], array_map(static fn (StaticFilesCandidateData $result): array => [
            $result->project->id,
            $result->project->slug,
            $result->outcome->deploymentId ?? '-',
            $result->outcome->skippedReason->value ?? '-',
        ], $results));

        $started = count(array_filter($results, static fn (StaticFilesCandidateData $result): bool => $result->outcome?->deploymentId !== null));
        $this->components->info("{$started} of ".count($results).' redeploy(s) started. Once each finishes, `serving_mode` of the project says `files`, or `container` when its node kept it a container (docs/CONFIGURATION.md lists the projects served as files).');

        return self::SUCCESS;
    }
}
