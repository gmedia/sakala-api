<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Classroom\SweepClassroomsAction;
use Illuminate\Console\Command;

/** The end of classes (ADR-026, slice A5): reminders, archive, purge reminders, purge, and removed seats. */
final class SweepClassroomsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'classrooms:sweep';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remind participants 7 days before a class ends, archive it at its end (projects asleep), remind 14 and 3 days before its data goes, delete its seats and participant data at purge_at, and delete seats of participants removed 14 days ago; runs whether or not SAKALA_LEARN_ENABLED is on';

    public function handle(SweepClassroomsAction $action): int
    {
        $sweep = $action->handle();

        if ($sweep->purgePaused) {
            $this->warn('SAKALA_CLASSROOM_PURGE_PAUSED is on: no class seat or participant data was deleted.');
        }

        $this->info("Reminded {$sweep->endReminded} class(es) of their end, archived {$sweep->archived}, sent purge reminders for {$sweep->purgeReminded}, purged {$sweep->purged}, deleted {$sweep->seatsDeleted} seat(s); {$sweep->failed} step(s) failed and wait for the next run.");

        return $sweep->failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
