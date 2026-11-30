<?php

declare(strict_types=1);

namespace App\Services\Institution;

use App\Data\Institution\CampusEmailData;
use App\Exceptions\Institution\CampusEmailDomainBlockedException;
use App\Exceptions\Institution\CampusEmailNotEligibleException;
use App\Models\InstitutionDomain;
use App\Services\CustomDomain\CustomDomainNameParser;
use Pdp\CannotProcessHost;
use Pdp\Domain;

/**
 * Decides whether an address is a campus email this installation accepts
 * (ADR-025), and which institution it belongs to.
 *
 * 1. Normalize: trim, lowercase, split at the last `@`, host to ASCII (IDNA);
 *    a trailing dot is refused. The local part must be an ASCII dot-atom:
 *    no quotes, comments, or non-ASCII, so one mailbox has one canonical form.
 * 2. Resolve the host with the ICANN section of the Public Suffix List
 *    (CustomDomainNameParser, the copy shipped with the API). The address is
 *    accepted when its public suffix, or its registrable domain, is one of
 *    `SAKALA_CAMPUS_EMAIL_SUFFIXES`, and a registrable domain exists.
 * 3. The institution is the registrable domain: `x@mhs.kampus.ac.id` and
 *    `y@student.kampus.ac.id` both belong to `kampus.ac.id`.
 * 4. A block matches the host and every suffix of it, from
 *    `SAKALA_CAMPUS_EMAIL_BLOCKED_DOMAINS` or institution_domains.
 */
final class CampusEmailMatcher
{
    /** RFC 5322 dot-atom in ASCII: atext characters, single dots between them, none at either end. */
    private const DOT_ATOM_LOCAL_PART = "/^[a-z0-9!#$%&'*+\\/=?^_`{|}~-]+(?:\\.[a-z0-9!#$%&'*+\\/=?^_`{|}~-]+)*$/";

    public function __construct(
        private readonly CustomDomainNameParser $parser,
        private readonly CampusVerificationPolicy $policy,
    ) {}

    /**
     * @throws CampusEmailNotEligibleException
     * @throws CampusEmailDomainBlockedException
     */
    public function match(string $input): CampusEmailData
    {
        $address = strtolower(trim($input));
        $at = strrpos($address, '@');

        if ($at === false || $at === 0 || str_ends_with($address, '.')) {
            throw CampusEmailNotEligibleException::address();
        }

        $local = substr($address, 0, $at);
        $host = $this->toAscii(substr($address, $at + 1));

        // Quoted local parts, comments, and non-ASCII would give one mailbox
        // several canonical forms (`"rani"@`, `rani(x)@`), so they are refused.
        if ($host === null || preg_match(self::DOT_ATOM_LOCAL_PART, $local) !== 1) {
            throw CampusEmailNotEligibleException::address();
        }

        $resolved = $this->parser->icannDomainOf($host);

        if ($resolved === null || ! $this->allowed($resolved['suffix'], $resolved['registrable'])) {
            throw CampusEmailNotEligibleException::domain();
        }

        if ($this->blocked($host)) {
            throw new CampusEmailDomainBlockedException;
        }

        return new CampusEmailData(
            email: "{$local}@{$host}",
            canonical: self::canonicalLocal($local)."@{$host}",
            host: $host,
            institutionDomain: $resolved['registrable'],
        );
    }

    /** Whether the host, or any suffix of it, is blocked. */
    public function blocked(string $host): bool
    {
        $suffixes = self::suffixesOf($host);

        if (array_intersect($suffixes, $this->policy->blockedDomains()) !== []) {
            return true;
        }

        return InstitutionDomain::query()
            ->whereIn('domain', $suffixes)
            ->whereNotNull('blocked_at')
            ->exists();
    }

    /** `nama+tugas` is `nama`: plus addressing delivers to the same mailbox. */
    private static function canonicalLocal(string $local): string
    {
        $base = explode('+', $local, 2)[0];

        return $base === '' ? $local : $base;
    }

    private function allowed(string $suffix, string $registrable): bool
    {
        foreach ($this->policy->emailSuffixes() as $entry) {
            if ($entry === $suffix || $entry === $registrable) {
                return true;
            }
        }

        return false;
    }

    private function toAscii(string $host): ?string
    {
        if ($host === '') {
            return null;
        }

        try {
            return strtolower(Domain::fromIDNA2008($host)->toAscii()->toString());
        } catch (CannotProcessHost) {
            return null;
        }
    }

    /**
     * `a.kampus.ac.id`, `kampus.ac.id`, `ac.id`, `id`.
     *
     * @return list<string>
     */
    private static function suffixesOf(string $host): array
    {
        $labels = explode('.', $host);
        $suffixes = [];

        for ($i = 0, $count = count($labels); $i < $count; $i++) {
            $suffixes[] = implode('.', array_slice($labels, $i));
        }

        return $suffixes;
    }
}
