<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Institution\InstallCampusProfileAction;
use App\Console\Commands\Concerns\AsksForAuditReason;
use App\Enums\LimitProfileGrant;
use App\Models\LimitProfile;
use App\Services\Institution\CampusProfileDefaultsCheck;
use Illuminate\Console\Command;

/**
 * Create the "Kampus terverifikasi" limit profile campus verification attaches
 * (ADR-025). The profile holds fixed numbers, so the command refuses when the
 * defaults of an ordinary account on this installation are larger: verifying
 * would then lower a quota. `--force` installs it anyway, with a warning.
 */
final class InstallCampusProfileCommand extends Command
{
    use AsksForAuditReason;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'institutions:install-campus-profile
        {--reason= : Why, kept in the audit trail}
        {--force : Install even when the profile is below the defaults of an ordinary account}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create the "Kampus terverifikasi" limit profile (1 database, 256 MB, no Valkey or bucket); an existing one is left as it is';

    public function handle(InstallCampusProfileAction $action, CampusProfileDefaultsCheck $check): int
    {
        $existing = LimitProfile::forGrant(LimitProfileGrant::CampusEmail);
        $lowered = $check->lowered($existing ?? new LimitProfile(InstallCampusProfileAction::values()));

        if ($existing === null && $lowered !== [] && ! $this->option('force')) {
            $this->components->error('The campus profile is below the defaults of an ordinary account on this installation, so verifying would lower these limits. Nothing changed.');
            $this->reportLowered($lowered);
            $this->line('  Make the installation defaults no larger than the profile (SAKALA_DATABASE_DEFAULT_* and the other settings in docs/CAMPUS_VERIFICATION.md), or run again with --force and raise the profile\'s numbers in the admin Console.');

            return self::FAILURE;
        }

        $reason = $this->reason();

        if ($reason === null) {
            return self::INVALID;
        }

        ['profile' => $profile, 'created' => $created] = $action->handle($reason);

        $created
            ? $this->components->info("Created limit profile \"{$profile->name}\" ({$profile->id}).")
            : $this->components->info("The campus limit profile already exists: \"{$profile->name}\" ({$profile->id}). Nothing changed; edit its numbers in the admin Console.");

        if ($lowered !== []) {
            $this->components->warn('This profile is below the defaults of an ordinary account on this installation; a verified account gets these lower limits:');
            $this->reportLowered($lowered);
        }

        return self::SUCCESS;
    }

    /** @param  list<array{field: string, default: int, profile: int}>  $lowered */
    private function reportLowered(array $lowered): void
    {
        $this->components->bulletList(array_map(
            static fn (array $limit): string => "{$limit['field']}: default {$limit['default']}, profile {$limit['profile']}",
            $lowered,
        ));
    }
}
