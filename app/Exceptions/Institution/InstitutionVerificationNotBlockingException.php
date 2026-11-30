<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/** Allowing a reclaim only applies to a revoked claim that still blocks its account. */
final class InstitutionVerificationNotBlockingException extends InstitutionVerificationRuleException
{
    public const CODE = 'INSTITUTION_VERIFICATION_NOT_BLOCKING';

    public const STATUS = 409;

    public const DESCRIPTION = 'The claim does not keep its account from the address: it was not revoked, or an admin already allowed the address again (`blocks_reclaim` is false).';

    public function __construct()
    {
        parent::__construct('Klaim ini tidak sedang menahan alamatnya, jadi tidak ada yang perlu dibuka.');
    }
}
