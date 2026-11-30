<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Institution\SweepCampusVerificationsAction;
use Illuminate\Console\Command;

/** Reminders, grace, and expiry of campus verifications (ADR-025). */
final class SweepInstitutionVerificationsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'institutions:sweep-verifications';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remind campus verifications 30 and 7 days before they end, start their grace, and release the campus profile after it; does nothing while SAKALA_CAMPUS_VERIFICATION_ENABLED is off';

    public function handle(SweepCampusVerificationsAction $action): int
    {
        $sweep = $action->handle();

        $this->info("Reminded {$sweep->reminded}, started grace for {$sweep->graceStarted}, expired {$sweep->expired}, deleted {$sweep->pendingDeleted} stale pending claim(s), cleared {$sweep->codesCleared} code(s).");

        return self::SUCCESS;
    }
}
