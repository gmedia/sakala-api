<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Abuse\PruneAbuseReportsAction;
use App\Actions\Abuse\PruneEgressMinutesAction;
use Illuminate\Console\Command;

final class PruneAbuseReportsCommand extends Command
{
    protected $signature = 'abuse:prune';

    protected $description = 'Delete abuse reports and outbound connection counts past their retention';

    public function handle(PruneAbuseReportsAction $reports, PruneEgressMinutesAction $egress): int
    {
        $this->info(sprintf('Pruned %d abuse reports.', $reports->handle()));
        $this->info(sprintf('Pruned %d minutes of outbound connection counts.', $egress->handle()));

        return self::SUCCESS;
    }
}
