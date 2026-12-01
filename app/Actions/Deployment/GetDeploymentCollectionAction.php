<?php

declare(strict_types=1);

namespace App\Actions\Deployment;

use App\Data\Deployment\GetDeploymentCollectionData;
use App\Models\Deployment;
use App\Models\Project;
use App\Services\Deployment\DeploymentQueuePosition;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class GetDeploymentCollectionAction
{
    public function __construct(
        private readonly DeploymentQueuePosition $queuePosition,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Deployment>
     */
    public function handle(
        Project $project,
        GetDeploymentCollectionData $data
    ): LengthAwarePaginator {
        $query = Deployment::query()
            // The project once, with what `rollback_target` reads.
            ->with([
                'project.activeDeployment.agentNode',
                'project.previousActiveDeployment',
                'agentNode',
                'imageSource:id,sequence',
                'rollbackTarget:id,sequence',
                'requester:id,name',
            ])
            ->whereBelongsTo($project)
            ->when(
                filled($data->search),
                fn ($query) => $query->where('sequence', (int) $data->search)
            );

        match ($data->filter) {
            '7_days' => $query->where('created_at', '>=', now()->subDays(7)),
            '30_days' => $query->where('created_at', '>=', now()->subDays(30)),
            default => null,
        };

        $page = $query
            ->orderByDesc('sequence')
            ->orderByDesc('id')
            ->paginate(
                perPage: $data->perPage,
                page: $data->page
            )
            ->withQueryString();

        // `queue_position` of every row in one query, not one per row.
        $this->queuePosition->load($page->items());

        return $page;
    }
}
