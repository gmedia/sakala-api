<?php

declare(strict_types=1);

namespace App\Exceptions\Database;

use App\Notifications\Messages\SakalaMailMessage;
use Carbon\CarbonImmutable;

/** The database or the workspace used up its exports of the last 24 hours. */
final class DatabaseExportLimitReachedException extends DatabaseRuleException
{
    public const CODE = 'DATABASE_EXPORT_LIMIT_REACHED';

    public const STATUS = 429;

    public const CONTEXT = ['scope' => 'string', 'limit' => 'integer', 'retry_at' => 'string'];

    public const DESCRIPTION = 'Too many exports in the last 24 hours of this database (`scope` `database`) or of the whole workspace (`workspace`). Every export whose dump ran counts, also a failed one. `retry_at` says when the next one is allowed.';

    public const string SCOPE_DATABASE = 'database';

    public const string SCOPE_WORKSPACE = 'workspace';

    public function __construct(
        public readonly string $scope,
        public readonly int $limit,
        public readonly CarbonImmutable $retryAt,
    ) {
        parent::__construct(sprintf(
            '%s sudah diekspor %d kali dalam 24 jam terakhir. Kamu bisa mencoba lagi mulai %s.',
            $scope === self::SCOPE_DATABASE ? 'Database ini' : 'Database di workspace ini',
            $limit,
            SakalaMailMessage::wib($retryAt),
        ));
    }

    /** @return array{scope: string, limit: int, retry_at: string} */
    public function context(): array
    {
        return ['scope' => $this->scope, 'limit' => $this->limit, 'retry_at' => $this->retryAt->toAtomString()];
    }
}
