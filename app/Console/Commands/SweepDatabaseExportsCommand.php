<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Database\SweepDatabaseExportsAction;
use Illuminate\Console\Command;

final class SweepDatabaseExportsCommand extends Command
{
    protected $signature = 'database-exports:sweep';

    protected $description = 'Delete database export files past their lifetime, and any object without a live export';

    public function handle(SweepDatabaseExportsAction $action): int
    {
        $sweep = $action->handle();

        $this->info("Ended {$sweep->expired} export(s), deleted {$sweep->objectsDeleted} object(s) and {$sweep->pruned} old row(s).");

        return self::SUCCESS;
    }
}
