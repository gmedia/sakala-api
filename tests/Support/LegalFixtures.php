<?php

declare(strict_types=1);

use App\Data\Legal\LegalChangeData;
use App\Enums\LegalDocument;
use App\Support\Legal\LegalChangeCatalog;

/**
 * Made-up versions of all three documents that take effect on 1 March 2027
 * WIB, so tests do not depend on the texts that are published.
 */
function announcedTogether(): void
{
    $change = static fn (LegalDocument $document, string $name, int $number, string $text): LegalChangeData => new LegalChangeData($document, "{$name}-v{$number}", "{$name}-v".($number - 1), [$text]);

    app()->instance(LegalChangeCatalog::class, new LegalChangeCatalog([
        $change(LegalDocument::Terms, 'syarat', 7, 'Syarat tujuh.'),
        $change(LegalDocument::Terms, 'syarat', 8, 'Syarat delapan.'),
        $change(LegalDocument::AcceptableUse, 'penggunaan-wajar', 8, 'Penggunaan wajar delapan.'),
        $change(LegalDocument::PrivacyNotice, 'privasi', 8, 'Privasi delapan.'),
        $change(LegalDocument::PrivacyNotice, 'privasi', 9, 'Privasi sembilan.'),
    ]));

    foreach (['terms' => ['syarat', 8], 'acceptable_use' => ['penggunaan-wajar', 8], 'privacy_notice' => ['privasi', 9]] as $document => [$name, $number]) {
        config()->set("sakala.legal.versions.{$document}", "{$name}-v{$number}");
        config()->set("sakala.legal.previous_versions.{$document}", "{$name}-v".($number - 1));
        config()->set("sakala.legal.effective_at.{$document}", '2027-03-01T00:00:00+07:00');
    }
}
