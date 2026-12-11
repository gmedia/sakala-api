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
    protected $signature = 'classrooms:delete-orphan-seats
        {--dry-run : List the seats without deleting anything}
        {--force : Also delete seats that still hold something before the date their owner was told}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete class seats no enrollment points to (left behind by deleting a class with removed participants), with their projects and resources; a seat that still holds something waits for the date its owner was told unless --force; safe to run again';

    public function handle(DeleteOrphanClassSeatsAction $action): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $action->handle($dryRun, (bool) $this->option('force'));

        foreach ($result->found as $seat) {
            $this->line(sprintf('%s %s, deletes_at %s', $seat['id'], $seat['holds_content'] ? 'holds content' : 'empty', $seat['deletes_at'] ?? 'unknown'));
        }

        $found = count($result->found);

        if ($dryRun) {
            $this->info("{$found} orphan class seat(s) found; nothing deleted (dry run).");

            return self::SUCCESS;
        }

        if ($result->purgePaused) {
            $this->warn("SAKALA_CLASSROOM_PURGE_PAUSED is on: {$found} orphan class seat(s) found, nothing deleted.");

            return self::SUCCESS;
        }

        $this->info("{$found} orphan class seat(s) found: deleted {$result->deleted}, {$result->waiting} wait for their announced date, {$result->pending} wait for their nodes, {$result->failed} failed; run again for the rest.");

        return $result->failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
