<?php

declare(strict_types=1);

namespace App\Actions\Project;

use App\Data\Project\UpdateProjectData;
use App\Models\Project;
use App\Services\Project\SearchHiddenRouteSync;
use Illuminate\Support\Facades\DB;

final class UpdateProjectAction
{
    public function __construct(private readonly SearchHiddenRouteSync $searchHiddenRoutes) {}

    public function handle(Project $project, UpdateProjectData $data): Project
    {
        $fingerprintBefore = $project->deploymentConfigFingerprint();

        $project->fill($data->toDatabaseArray());

        // The detected port belongs to the directory that was inspected.
        if ($project->isDirty('root_directory')) {
            $project->detected_port = null;
        }

        // Only a real change to what the next deployment receives needs a
        // redeploy; the fingerprint is the one definition of that.
        if ($project->deploymentConfigFingerprint() !== $fingerprintBefore) {
            $project->config_changed_at = now()->toImmutable();
        }

        // Together, so the setting is never saved without its command.
        DB::transaction(function () use ($project): void {
            $project->save();

            if ($project->wasChanged('search_hidden')) {
                $this->searchHiddenRoutes->sync($project);
            }
        });

        return $project->fresh();
    }
}
