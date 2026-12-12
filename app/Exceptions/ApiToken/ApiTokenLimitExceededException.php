<?php

declare(strict_types=1);

namespace App\Exceptions\ApiToken;

/** The account holds as many unexpired tokens as it may. */
final class ApiTokenLimitExceededException extends ApiTokenRuleException
{
    public const CODE = 'API_TOKEN_LIMIT_EXCEEDED';

    public const STATUS = 422;

    public const CONTEXT = ['limit' => 'integer', 'current' => 'integer'];

    public const DESCRIPTION = 'The account holds as many unexpired API tokens as it may (`limit`, `current`), across every workspace. Expired tokens do not count; revoking one makes room.';

    public function __construct(
        public readonly int $limit,
        public readonly int $current,
    ) {
        parent::__construct(sprintf('Kamu sudah punya %d token aktif. Cabut yang tidak dipakai dulu.', $current));
    }

    /** @return array{limit: int, current: int} */
    public function context(): array
    {
        return ['limit' => $this->limit, 'current' => $this->current];
    }
}
