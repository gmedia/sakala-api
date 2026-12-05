<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Uptime\PruneUptimeIncidentsAction;
use Illuminate\Console\Command;

final class PruneUptimeIncidentsCommand extends Command
{
    protected $signature = 'uptime:prune';

    protected $description = 'Delete uptime incidents that ended longer ago than the retention';

    public function handle(PruneUptimeIncidentsAction $action): int
    {
        $this->info(sprintf('Pruned %d uptime incidents.', $action->handle()));

        return self::SUCCESS;
    }
}
