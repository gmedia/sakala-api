<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use App\Notifications\Messages\SakalaMailMessage;
use Carbon\CarbonImmutable;

/** The account just gained a way to confirm itself, which says nothing yet about who created it. */
final class DatabaseExportCredentialsNewException extends DatabaseRuleException
{
    public const CODE = 'DATABASE_EXPORT_CREDENTIALS_NEW';

    public const STATUS = 409;

    public const CONTEXT = ['retry_at' => 'string'];

    public const DESCRIPTION = 'This account created its first password, two-factor authentication, or new recovery codes less than 24 hours ago. Exports and links wait until `retry_at`, so that its owner can notice a change they did not make.';

    public function __construct(
        public readonly CarbonImmutable $retryAt,
    ) {
        parent::__construct(sprintf(
            'Kata sandi pertama, verifikasi dua langkah, atau kode cadangan akunmu baru saja dibuat. Demi keamanan, kamu baru bisa mengekspor database mulai %s.',
            SakalaMailMessage::wib($retryAt),
        ));
    }

    /** @return array{retry_at: string} */
    public function context(): array
    {
        return ['retry_at' => $this->retryAt->toAtomString()];
    }
}
