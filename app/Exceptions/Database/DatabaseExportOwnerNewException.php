<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use App\Notifications\Messages\SakalaMailMessage;
use Carbon\CarbonImmutable;

/** The account just became an owner because another owner made it one, which says nothing yet about who did that. */
final class DatabaseExportOwnerNewException extends DatabaseRuleException
{
    public const CODE = 'DATABASE_EXPORT_OWNER_NEW';

    public const STATUS = 409;

    public const CONTEXT = ['retry_at' => 'string'];

    public const DESCRIPTION = 'Another owner made this account an owner of the workspace less than 24 hours ago. Exports and links wait until `retry_at`, so that the other owners can notice a change they did not make.';

    public function __construct(
        public readonly CarbonImmutable $retryAt,
    ) {
        parent::__construct(sprintf(
            'Kamu baru menjadi pemilik workspace ini. Demi keamanan, kamu baru bisa mengekspor database mulai %s.',
            SakalaMailMessage::wib($retryAt),
        ));
    }

    /** @return array{retry_at: string} */
    public function context(): array
    {
        return ['retry_at' => $this->retryAt->toAtomString()];
    }
}
