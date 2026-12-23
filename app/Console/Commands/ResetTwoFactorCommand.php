<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Admin\ResetUserTwoFactorAction;
use App\Console\Commands\Concerns\AsksForAuditReason;
use App\Exceptions\TwoFactor\TwoFactorNotEnabledException;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * The admin reset for when no admin can do it: the only admin lost the device
 * and the recovery codes. Unlike the admin API it also takes admin accounts.
 */
final class ResetTwoFactorCommand extends Command
{
    use AsksForAuditReason;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'user:reset-two-factor
        {email : Email of the account}
        {--reason= : Why, stored in the audit event (asked for in a terminal when missing)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remove the two-factor authentication of an account whose owner lost the device and the recovery codes';

    public function handle(ResetUserTwoFactorAction $action): int
    {
        /** @var string $rawEmail */
        $rawEmail = $this->argument('email');
        $email = Str::lower(trim($rawEmail));
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->components->error("No user has the email {$email}. Nothing changed.");

            return self::FAILURE;
        }

        $reason = $this->reason();

        if ($reason === null) {
            return self::FAILURE;
        }

        // The trait lets a run that cannot prompt go without one; a reset never does.
        if ($reason === '') {
            $this->components->error('A reset needs --reason. Nothing changed.');

            return self::FAILURE;
        }

        try {
            $action->handleFromConsole($user, $reason);
        } catch (TwoFactorNotEnabledException) {
            $this->components->error("{$user->email} does not use two-factor authentication. Nothing changed.");

            return self::FAILURE;
        }

        $this->components->info("Removed two-factor authentication from {$user->email} (username {$user->username}).");
        $this->line('  Every session of the account ended and its API tokens were revoked.');
        $this->line('  Until its owner enrols again, a password or a linked provider alone opens the account: enrol right away.');
        $this->line('  Recorded in the audit log as '.ResetUserTwoFactorAction::AUDIT_ACTION.'.');

        return self::SUCCESS;
    }
}
