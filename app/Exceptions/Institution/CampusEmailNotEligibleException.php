<?php

declare(strict_types=1);

namespace App\Exceptions\Institution;

/**
 * The address cannot be used for campus verification. `reason` says which
 * part to change: the domain (`domain`), or the way the address is written
 * (`address`: quotes, comments, or accented letters before the `@`, or a host
 * that is not a domain), so a campus address is never told to end in .ac.id.
 */
final class CampusEmailNotEligibleException extends InstitutionVerificationRuleException
{
    public const CODE = 'CAMPUS_EMAIL_NOT_ELIGIBLE';

    public const STATUS = 422;

    public const CONTEXT = ['reason' => 'string'];

    public const DESCRIPTION = 'The address is not a campus email this installation accepts. `reason` is `domain` when its domain is not under an allowed suffix (`ac.id` on Sakala) or is the suffix itself, and `address` when the address is written in a form verification does not take: quotes, comments, or non-ASCII letters before the `@`, or a host that is not a valid domain. Nothing was sent.';

    public const REASON_DOMAIN = 'domain';

    public const REASON_ADDRESS = 'address';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function domain(): self
    {
        return new self(self::REASON_DOMAIN, 'Pakai email kampus dengan akhiran .ac.id, misalnya nama@mhs.kampusmu.ac.id.');
    }

    public static function address(): self
    {
        return new self(self::REASON_ADDRESS, 'Tulis email kampusmu tanpa tanda kutip, tanda kurung, atau huruf beraksen, misalnya nama@mhs.kampusmu.ac.id.');
    }

    /** @return array{reason: string} */
    public function context(): array
    {
        return ['reason' => $this->reason];
    }
}
