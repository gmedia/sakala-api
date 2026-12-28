<?php

declare(strict_types=1);

namespace App\Actions\Project;

use App\Data\Project\UpdateProjectData;
use App\Models\Project;
use App\Models\User;
use App\Services\Project\SearchHiddenRouteSync;
use App\Support\Database\TransactionRetry;
use App\Support\Project\WorkloadAudit;
use Illuminate\Support\Facades\DB;

final class UpdateProjectAction
{
    public function __construct(private readonly SearchHiddenRouteSync $searchHiddenRoutes) {}

    public function handle(Project $project, UpdateProjectData $data, User $user): Project
    {
        // Read again under the lock, and all of it inside the transaction, so
        // a retry after a deadlock with the node's claim saves the values
        // again, and of two changes at once the last one wins.
        DB::transaction(function () use ($project, $data, $user): void {
            $locked = Project::query()->lockForUpdate()->findOrFail($project->id);
            $fingerprintBefore = $locked->deploymentConfigFingerprint();

            $locked->fill($data->toDatabaseArray());

            // The detected port belongs to the directory that was inspected.
            if ($locked->isDirty('root_directory')) {
                $locked->detected_port = null;
            }

            // Only a real change to what the next deployment receives needs a
            // redeploy; the fingerprint is the one definition of that.
            if ($locked->deploymentConfigFingerprint() !== $fingerprintBefore) {
                $locked->config_changed_at = now()->toImmutable();
            }

            $locked->save();

            // Together, so the setting is never saved without its command.
            if ($locked->wasChanged('search_hidden')) {
                $this->searchHiddenRoutes->sync($locked);
                WorkloadAudit::record($user, WorkloadAudit::SEARCH_HIDDEN_UPDATED, $locked, ['search_hidden' => $locked->search_hidden]);
            }
        }, TransactionRetry::ATTEMPTS);

        return $project->fresh();
    }
}
