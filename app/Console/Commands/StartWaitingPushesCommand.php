<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\Deployment\StartWaitingPushesJob;
use App\Models\WaitingPush;
use Illuminate\Console\Command;

final class StartWaitingPushesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'deployments:start-waiting-pushes';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Queue the start of pushes that wait for a deployment or build slot, and let go of those that waited too long';

    public function handle(): int
    {
        $workspaceIds = WaitingPush::query()->distinct()->pluck('workspace_id');

        foreach ($workspaceIds as $workspaceId) {
            StartWaitingPushesJob::dispatch($workspaceId);
        }

        $this->info(sprintf('Queued %d workspace(s) with waiting pushes.', $workspaceIds->count()));

        return self::SUCCESS;
    }
}
