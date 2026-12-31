<?php

declare(strict_types=1);

namespace App\Exceptions\Auth;

use App\Exceptions\ManagedResourceRuleException;

/** One answer for every link that cannot be applied, so it does not tell which accounts exist. */
final class EmailLinkInvalidException extends ManagedResourceRuleException
{
    public const CODE = 'EMAIL_LINK_INVALID';

    public const STATUS = 422;

    public const DESCRIPTION = 'The link cannot be applied: it expired, was altered, belongs to an address the account no longer uses or asked for, or the account is gone. Nothing changed; a new link is needed.';

    public function __construct()
    {
        parent::__construct('Tautan ini salah atau sudah tidak berlaku. Minta tautan baru dari Sakala.');
    }
}
