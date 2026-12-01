<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Assignment\TakeAssignmentSnapshotsAction;
use Illuminate\Console\Command;

final class TakeAssignmentSnapshotsCommand extends Command
{
    protected $signature = 'assignments:snapshot';

    protected $description = 'Record the participant counts of every assignment whose deadline has passed, once per deadline, without any participant in them';

    public function handle(TakeAssignmentSnapshotsAction $action): int
    {
        $this->info(sprintf('Took %d assignment snapshots.', $action->handle()));

        return self::SUCCESS;
    }
}
