<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Legal\AnnounceLegalChangeAction;
use App\Data\Legal\LegalChangeData;
use App\Enums\LegalDocument;
use App\Notifications\Messages\SakalaMailMessage;
use App\Support\Legal\LegalChangeCatalog;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;

/**
 * Emails every verified account about a new legal document version before it
 * takes effect, or about several in one email (--with). Safe to run again:
 * nobody is told about a version twice.
 * Prints counts only, never an address.
 */
final class AnnounceLegalChangeCommand extends Command
{
    protected $signature = 'legal:announce-change
                            {version : The new version, for example privasi-v5; it needs a summary in LegalChangeCatalog}
                            {--effective= : Effective date, YYYY-MM-DD in WIB (defaults to the configured one; must match it when both exist)}
                            {--dry-run : Count the accounts that would get the email, and queue nothing}
                            {--limit= : Queue at most this many emails in this run, for a daily sending quota}
                            {--interval=1 : Seconds between two emails}
                            {--with=* : Another version that takes effect at the same moment, announced in the same email; repeatable}';

    protected $description = 'Queue the change announcement of a legal document version to every verified account that has not had it';

    public function handle(LegalChangeCatalog $catalog, AnnounceLegalChangeAction $action): int
    {
        $changes = $this->changes($catalog);

        if ($changes === null) {
            return self::FAILURE;
        }

        $effectiveAt = $this->commonEffectiveAt($changes);

        if ($effectiveAt === null) {
            return self::FAILURE;
        }

        $versions = implode(', ', array_map(static fn (LegalChangeData $change): string => $change->version, $changes));

        if (now()->gte($effectiveAt)) {
            $this->error("{$versions} took effect on ".SakalaMailMessage::wib($effectiveAt).'. Changes are announced before they take effect.');

            return self::FAILURE;
        }

        $limit = $this->nonNegativeInt('limit');
        $interval = $this->nonNegativeInt('interval');

        if ($limit === false || $interval === false || $interval === null) {
            $this->error('--limit and --interval take a whole number of 0 or more.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! config('sakala.email_delivery_enabled')) {
            $this->error('Email delivery is off (sakala.email_delivery_enabled), so nothing can be sent.');

            return self::FAILURE;
        }

        $result = $action->handle($changes, $effectiveAt, $dryRun, $limit, $interval);
        $when = SakalaMailMessage::wib($effectiveAt);

        $this->table(['Version', 'Effective', 'Already announced', 'Waiting', $dryRun ? 'Would queue' : 'Queued'], [[
            $versions,
            $when,
            (string) $result->alreadyAnnounced,
            (string) $result->pending,
            (string) ($dryRun ? ($limit === null ? $result->pending : min($limit, $result->pending)) : $result->queued),
        ]]);

        if ($result->partlyAnnounced > 0) {
            $this->info("{$result->partlyAnnounced} of the waiting accounts already had an email about some of these versions; theirs is about the rest only.");
        }

        if ($dryRun) {
            $this->info('Dry run: nothing was queued.');
        } elseif ($result->queued > 0) {
            $this->info("Queued {$result->queued} emails, about {$interval} s apart. A queue worker sends them.");
        }

        return self::SUCCESS;
    }

    /**
     * The versions to announce, in the order of LegalDocument. Null after
     * printing why, when one of them cannot be announced.
     *
     * @return non-empty-list<LegalChangeData>|null
     */
    private function changes(LegalChangeCatalog $catalog): ?array
    {
        /** @var list<string> $with */
        $with = $this->option('with');
        $changes = [];

        foreach ([(string) $this->argument('version'), ...$with] as $version) {
            $change = $catalog->find($version);

            if ($change === null) {
                $this->error("No summary for {$version}. Known: ".implode(', ', array_keys($catalog->all())).'.');

                return null;
            }

            $document = $change->document;

            if ($document->latestVersion() !== $version) {
                $this->error("The API publishes {$document->latestVersion()} for {$document->value}, not {$version}. Deploy the configuration first.");

                return null;
            }

            $changes[$document->value] = $change;
        }

        $ordered = [];

        foreach (LegalDocument::cases() as $document) {
            if (isset($changes[$document->value])) {
                $ordered[] = $changes[$document->value];
            }
        }

        return $ordered === [] ? null : $ordered;
    }

    /**
     * Null after printing why, when a date is unusable or they differ: one
     * email names one date.
     *
     * @param  non-empty-list<LegalChangeData>  $changes
     */
    private function commonEffectiveAt(array $changes): ?CarbonImmutable
    {
        $common = null;

        foreach ($changes as $change) {
            $effectiveAt = $this->effectiveAt($change->document->effectiveAt());

            if ($effectiveAt === null) {
                return null;
            }

            if ($common !== null && ! $common->eq($effectiveAt)) {
                $this->error("{$change->version} takes effect on ".SakalaMailMessage::wib($effectiveAt).", {$changes[0]->version} on ".SakalaMailMessage::wib($common).'. Announce them separately.');

                return null;
            }

            $common = $effectiveAt;
        }

        return $common;
    }

    /** Null after printing why, when the date is unusable. */
    private function effectiveAt(?CarbonImmutable $configured): ?CarbonImmutable
    {
        $option = $this->option('effective');

        if ($option === null || $option === '') {
            if ($configured === null) {
                $this->error('No effective date is configured for this document; pass --effective=YYYY-MM-DD.');
            }

            return $configured;
        }

        try {
            $given = CarbonImmutable::createFromFormat('!Y-m-d', (string) $option, SakalaMailMessage::TIMEZONE);
        } catch (InvalidFormatException) {
            $given = null;
        }

        if (! $given instanceof CarbonImmutable) {
            $this->error('--effective takes a date as YYYY-MM-DD.');

            return null;
        }

        if ($configured !== null && ! $configured->eq($given)) {
            $this->error('--effective '.SakalaMailMessage::wib($given).' differs from the configured '.SakalaMailMessage::wib($configured).'.');

            return null;
        }

        return $given;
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
