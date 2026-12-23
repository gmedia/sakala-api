<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Abuse\DetectSustainedCpuAction;
use Illuminate\Console\Command;

final class DetectSustainedCpuCommand extends Command
{
    protected $signature = 'abuse:detect-cpu';

    protected $description = 'Report projects whose containers spend an hour at their CPU limit';

    public function handle(DetectSustainedCpuAction $action): int
    {
        $this->info(sprintf('Found %d projects at their CPU limit.', $action->handle()));

        return self::SUCCESS;
    }
}
