<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Institution\InstallCampusProfileAction;
use App\Console\Commands\Concerns\AsksForAuditReason;
use Illuminate\Console\Command;

/** Create the "Kampus terverifikasi" limit profile campus verification attaches (ADR-025). */
final class InstallCampusProfileCommand extends Command
{
    use AsksForAuditReason;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'institutions:install-campus-profile {--reason= : Why, kept in the audit trail}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create the "Kampus terverifikasi" limit profile (1 database, 256 MB, no Valkey or bucket); an existing one is left as it is';

    public function handle(InstallCampusProfileAction $action): int
    {
        $reason = $this->reason();

        if ($reason === null) {
            return self::INVALID;
        }

        ['profile' => $profile, 'created' => $created] = $action->handle($reason);

        $created
            ? $this->components->info("Created limit profile \"{$profile->name}\" ({$profile->id}).")
            : $this->components->info("The campus limit profile already exists: \"{$profile->name}\" ({$profile->id}). Nothing changed; edit its numbers in the admin Console.");

        return self::SUCCESS;
    }
}
