<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/** An admin tried to revoke a claim that already ended. */
final class InstitutionVerificationNotActiveException extends InstitutionVerificationRuleException
{
    public const CODE = 'INSTITUTION_VERIFICATION_NOT_ACTIVE';

    public const STATUS = 409;

    public const CONTEXT = ['status' => 'string'];

    public const DESCRIPTION = 'Only a pending, verified, or grace claim can be revoked; `status` is the claim\'s current status.';

    public function __construct(
        public readonly string $status,
    ) {
        parent::__construct('Klaim ini sudah berakhir, jadi tidak bisa dicabut lagi.');
    }

    /** @return array{status: string} */
    public function context(): array
    {
        return ['status' => $this->status];
    }
}
