<?php

declare(strict_types=1);

namespace App\Data\CustomDomain;

use App\Enums\CustomDomainCheckReason;
use App\Enums\CustomDomainRoutingMatch;

/**
 * What one DNS check of a claim found (CustomDomainChecker). It passes only
 * when ownership, pointing, and CAA all pass; `reasons` lists every failure.
 * A check that did not pass is inconclusive when every reason is one that
 * does not count (`dns_error`): Sakala could not ask, so nothing is known
 * about the domain's DNS.
 */
final readonly class CustomDomainCheckResultData
{
    /**
     * @param  list<CustomDomainCheckReason>  $reasons
     */
    public function __construct(
        public bool $ownership,
        public bool $routing,
        public bool $caa,
        public array $reasons,
        public ?CustomDomainRoutingMatch $routingMatch,
        /** The first DNS lookup error of the check, for the log; null when every question was answered. */
        public ?string $dnsError = null,
    ) {}

    public function passed(): bool
    {
        return $this->reasons === [] && $this->ownership && $this->routing && $this->caa;
    }

    /** Did not pass, and only because Sakala could not ask: nothing here counts toward failing. */
    public function inconclusive(): bool
    {
        if ($this->passed() || $this->reasons === []) {
            return false;
        }

        foreach ($this->reasons as $reason) {
            if ($reason->counts()) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    public function reasonValues(): array
    {
        return array_map(static fn (CustomDomainCheckReason $reason): string => $reason->value, $this->reasons);
    }

    /** The same result, failed because another project holds the name. */
    public function taken(): self
    {
        return new self($this->ownership, $this->routing, $this->caa, [...$this->reasons, CustomDomainCheckReason::DomainTaken], $this->routingMatch, $this->dnsError);
    }
}
