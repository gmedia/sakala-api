<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Database\DeleteAllDatabaseExportsAction;
use App\Services\Database\DatabaseExportRules;
use Illuminate\Console\Command;

/** Run before going back to an API or agent without database exports (docs/API_CONVENTIONS.md, "Ekspor isi database"). */
final class DeleteAllDatabaseExportsCommand extends Command
{
    protected $signature = 'database-exports:delete-all {--force : Do not ask for confirmation}';

    protected $description = 'Delete every database export file and its commands, before downgrading the API or the agent';

    public function handle(DeleteAllDatabaseExportsAction $action): int
    {
        if (DatabaseExportRules::enabled()) {
            $this->error('Database exports are still on. Set SAKALA_DATABASE_EXPORTS_ENABLED=false first, so no new one appears.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('Delete every database export file, also those owners have not downloaded yet?')) {
            return self::FAILURE;
        }

        $running = $action->handle();

        if ($running > 0) {
            $this->error("{$running} export(s) still run on a node and were asked to stop. Run this again in a minute.");

            return self::FAILURE;
        }

        $this->info('No database export file or command is left.');

        return self::SUCCESS;
    }
}
