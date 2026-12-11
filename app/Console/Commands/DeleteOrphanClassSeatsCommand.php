<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Classroom\DeleteOrphanClassSeatsAction;
use Illuminate\Console\Command;

/** One-off repair (ADR-026): class seats left behind by deleting a class before the fix of 11 December 2026. */
final class DeleteOrphanClassSeatsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'classrooms:delete-orphan-seats {--dry-run : List the seats without deleting anything}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete class seats no enrollment points to (left behind by deleting a class with removed participants), with their projects and resources; safe to run again';

    public function handle(DeleteOrphanClassSeatsAction $action): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $action->handle($dryRun);

        foreach ($result->found as $seatId) {
            $this->line($seatId);
        }

        if ($dryRun) {
            $this->info(count($result->found).' orphan class seat(s) found; nothing deleted (dry run).');

            return self::SUCCESS;
        }

        $this->info(count($result->found)." orphan class seat(s) found: deleted {$result->deleted}, {$result->pending} wait for their nodes, {$result->failed} failed; run again for the rest.");

        return $result->failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
