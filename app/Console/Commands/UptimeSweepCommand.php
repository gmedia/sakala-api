<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Uptime\SweepUptimeStatesAction;
use Illuminate\Console\Command;

final class UptimeSweepCommand extends Command
{
    protected $signature = 'uptime:sweep';

    protected $description = 'Stop monitoring projects whose node sent no uptime check recently, ending their open incident without an email';

    public function handle(SweepUptimeStatesAction $action): int
    {
        $this->info(sprintf('%d projects are no longer monitored.', $action->handle()));

        return self::SUCCESS;
    }
}
