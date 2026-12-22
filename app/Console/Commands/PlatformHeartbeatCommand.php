<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\System\SchedulerHeartbeat;
use Illuminate\Console\Command;

/** Shows that the scheduler runs. Scheduled every minute in routes/console.php; read by `platform:health`. */
final class PlatformHeartbeatCommand extends Command
{
    protected $signature = 'platform:heartbeat';

    protected $description = 'Record that the scheduler is running, for platform:health';

    public function handle(SchedulerHeartbeat $heartbeat): int
    {
        $heartbeat->record();

        $this->info('Recorded the scheduler heartbeat.');

        return self::SUCCESS;
    }
}
