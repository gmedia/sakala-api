<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Institution\InviteCampusAccountsAction;
use App\Enums\LegalDocument;
use App\Models\User;
use App\Notifications\Messages\SakalaMailMessage;
use App\Services\Institution\CampusInvitationRules;
use App\Services\Institution\CampusLoginEmailOffer;
use Illuminate\Console\Command;

/**
 * Emails the accounts whose login email is a campus address and that never
 * used campus verification, once each (ADR-025). Prints counts only, never an
 * address. `--leave-out` records an objection and sends nothing.
 */
final class InviteCampusAccountsCommand extends Command
{
    protected $signature = 'institutions:invite-campus-accounts
                            {--dry-run : Count the accounts that would get the email, and queue nothing}
                            {--limit= : Queue at most this many emails in this run, for a daily sending quota}
                            {--interval=1 : Seconds between two emails}
                            {--leave-out=* : ID of an account that objected: it never gets the email. Only records that; repeatable}';

    protected $description = 'Queue the one-time campus verification invitation to accounts whose own email is a campus address';

    public function handle(InviteCampusAccountsAction $action, CampusLoginEmailOffer $offer): int
    {
        /** @var list<string> $objections */
        $objections = $this->option('leave-out');

        if ($objections !== []) {
            return $this->leaveOut($action, $objections);
        }

        $limit = $this->nonNegativeInt('limit');
        $interval = $this->nonNegativeInt('interval');

        if ($limit === false || $interval === false || $interval === null) {
            $this->error('--limit and --interval take a whole number of 0 or more.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $refusal = $this->refusal($offer);

        if (! $dryRun && $refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $result = $action->handle($dryRun, $limit, $interval);

        $this->table(['Already invited', 'Not sent yet', 'Objected', 'Waiting', $dryRun ? 'Would queue' : 'Queued', 'Places left'], [[
            (string) $result->alreadyInvited,
            (string) $result->notSentYet,
            (string) $result->optedOut,
            (string) $result->waiting,
            (string) ($dryRun ? min($limit ?? $result->waiting, $result->waiting) : $result->queued),
            (string) $result->placesLeft,
        ]]);

        if ($dryRun) {
            $this->info('Dry run: nothing was queued.');

            if ($refusal !== null) {
                $this->warn("Without --dry-run this is refused now: {$refusal}");
            }
        } elseif ($result->queued > 0) {
            $this->info("Queued {$result->queued} emails, about {$interval} s apart. A queue worker sends them.");
        }

        return self::SUCCESS;
    }

    /** Why nothing may be sent now, or null. */
    private function refusal(CampusLoginEmailOffer $offer): ?string
    {
        if (! CampusInvitationRules::coveredByNotice()) {
            return 'The privacy notice in force ('.LegalDocument::PrivacyNotice->currentVersion().') does not name this email. privasi-v6 does, from '.SakalaMailMessage::wib(CampusInvitationRules::allowedFrom()).'.';
        }

        if (! config('sakala.email_delivery_enabled')) {
            return 'Email delivery is off (sakala.email_delivery_enabled), so nothing can be sent.';
        }

        return $offer->current() === null
            ? 'Campus verification has nothing to offer: it is off, its profile is not installed or gives no more database room than an ordinary account has or lowers another of its limits, or the total limit is reached.'
            : null;
    }

    /** @param  non-empty-list<string>  $ids */
    private function leaveOut(InviteCampusAccountsAction $action, array $ids): int
    {
        $status = self::SUCCESS;

        foreach ($ids as $id) {
            $user = ctype_digit($id) ? User::query()->find((int) $id) : null;

            if ($user === null) {
                $this->error("No account has ID {$id}.");
                $status = self::FAILURE;

                continue;
            }

            $sentAt = $action->leaveOut($user);

            $this->info("Account {$user->id} is left out.".($sentAt === null ? '' : ' Its invitation already went out on '.SakalaMailMessage::wib($sentAt).'.'));
        }

        return $status;
    }

    /** Null when the option is absent, false when it is not a whole number of 0 or more. */
    private function nonNegativeInt(string $name): int|false|null
    {
        $value = $this->option($name);

        if ($value === null || $value === '') {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $parsed === false ? false : $parsed;
    }
}
