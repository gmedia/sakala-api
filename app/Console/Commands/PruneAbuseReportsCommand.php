<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Abuse\PruneAbuseReportsAction;
use Illuminate\Console\Command;

final class PruneAbuseReportsCommand extends Command
{
    protected $signature = 'abuse:prune';

    protected $description = 'Delete abuse reports closed longer ago than the retention';

    public function handle(PruneAbuseReportsAction $action): int
    {
        $this->info(sprintf('Pruned %d abuse reports.', $action->handle()));

        return self::SUCCESS;
    }
}
