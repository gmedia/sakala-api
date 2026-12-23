<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Usage\SnapshotStorageUsageAction;
use App\Services\Usage\UsagePolicy;
use Illuminate\Console\Command;

final class SnapshotStorageUsageCommand extends Command
{
    protected $signature = 'usage:snapshot-storage';

    protected $description = 'Sample database, bucket, and Valkey sizes per workspace, once per hour';

    public function handle(SnapshotStorageUsageAction $action): int
    {
        if (! UsagePolicy::enabled()) {
            $this->info('Usage metering is off (SAKALA_USAGE_METERING_ENABLED).');

            return self::SUCCESS;
        }

        $this->info($action->handle() ? 'Storage of this hour sampled.' : 'This hour was already sampled.');

        return self::SUCCESS;
    }
}
