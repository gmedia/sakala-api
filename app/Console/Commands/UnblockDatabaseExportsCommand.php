<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Workspace;
use App\Services\Database\DatabaseExportBlock;
use Illuminate\Console\Command;

/**
 * Opens the exports of a workspace whose suspended project is gone, so there
 * is no suspension left to lift.
 */
final class UnblockDatabaseExportsCommand extends Command
{
    protected $signature = 'database-exports:unblock {workspace : ID of the workspace} {--reason= : Why, kept in the audit trail}';

    protected $description = 'Open the database exports of a workspace again after a suspension';

    public function handle(DatabaseExportBlock $block): int
    {
        $reason = trim((string) $this->option('reason'));

        if ($reason === '') {
            $this->error('Give a --reason; it is kept in the audit trail.');

            return self::FAILURE;
        }

        $workspace = Workspace::query()->find((string) $this->argument('workspace'));

        if ($workspace === null) {
            $this->error('No such workspace.');

            return self::FAILURE;
        }

        if ($block->hasLiveSuspension($workspace)) {
            $this->error('A project of this workspace is still suspended. Lift that suspension instead; it opens the exports too.');

            return self::FAILURE;
        }

        $this->info($block->openByOperator($workspace, $reason)
            ? "Database exports of workspace {$workspace->id} are open again."
            : "Database exports of workspace {$workspace->id} were not closed.");

        return self::SUCCESS;
    }
}
