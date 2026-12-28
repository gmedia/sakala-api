<?php

declare(strict_types=1);

namespace App\Actions\Legal;

use App\Data\Legal\LegalDocumentStateData;
use App\Enums\LegalAcceptanceAction;
use App\Enums\LegalDocument;
use App\Enums\LegalDocumentStatus;
use App\Models\LegalAcceptance;
use App\Models\User;
use App\Support\Legal\LegalChangeCatalog;
use Illuminate\Support\Collection;

/**
 * Every legal document with the version in force, whether it waits for this
 * account's agreement, and what changed, for the Console's acceptance screen.
 */
final class GetLegalDocumentStatesAction
{
    public function __construct(
        private readonly LegalChangeCatalog $catalog,
    ) {}

    /** @return list<LegalDocumentStateData> */
    public function handle(User $user): array
    {
        $acceptances = $user->legalAcceptances()->orderBy('id')->get();

        return array_map(fn (LegalDocument $document): LegalDocumentStateData => $this->state(
            $document,
            $acceptances->where('document', $document)->map(static fn (LegalAcceptance $acceptance): string => $acceptance->version)->values(),
        ), LegalDocument::cases());
    }

    /** @param  Collection<int, string>  $recorded  Oldest first. */
    private function state(LegalDocument $document, Collection $recorded): LegalDocumentStateData
    {
        $version = $document->currentVersion();
        $last = $recorded->last();
        $asks = $document->action() === LegalAcceptanceAction::Accepted;

        if ($recorded->contains($version)) {
            return new LegalDocumentStateData($document, LegalDocumentStatus::Current, $version, $last, null, []);
        }

        // Agreement covers everything since the version agreed to. A notice was
        // announced each time it changed, so its last change is enough. An
        // account without any record never knew an older version.
        $since = $last === null || $asks ? $last : $this->catalog->find($version)?->previousVersion;
        $changes = $since === null ? null : $this->catalog->changesSince($since, $version);

        return new LegalDocumentStateData(
            document: $document,
            status: $asks ? LegalDocumentStatus::NeedsAgreement : LegalDocumentStatus::Changed,
            version: $version,
            recordedVersion: $last,
            changesSince: $changes === null ? null : $since,
            changes: $changes ?? [],
        );
    }
}
