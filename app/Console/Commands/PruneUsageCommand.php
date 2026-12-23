<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Usage\PruneUsageAction;
use Illuminate\Console\Command;

final class PruneUsageCommand extends Command
{
    protected $signature = 'usage:prune';

    protected $description = 'Delete usage days and samples older than the retention';

    public function handle(PruneUsageAction $action): int
    {
        $this->info(sprintf('Pruned %d usage rows.', $action->handle()));

        return self::SUCCESS;
    }
}
