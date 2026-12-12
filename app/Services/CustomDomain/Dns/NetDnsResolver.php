<?php

declare(strict_types=1);

namespace App\Services\CustomDomain\Dns;

use App\Data\CustomDomain\CaaRecordData;
use App\Services\CustomDomain\CustomDomainNameParser;
use App\Services\CustomDomain\CustomDomainPolicy;
use Closure;
use NetDNS2\Data\Text;
use NetDNS2\ENUM\RR\Code;
use NetDNS2\Exception as NetDnsException;
use NetDNS2\Resolver;
use NetDNS2\RR;
use NetDNS2\RR\A;
use NetDNS2\RR\AAAA;
use NetDNS2\RR\CAA;
use NetDNS2\RR\CNAME;
use NetDNS2\RR\NS;
use NetDNS2\RR\TXT;

/**
 * DnsResolver over mikepultz/netdns2. Records of a name are asked from the
 * authoritative name servers of its zone, as a certificate authority does,
 * so a negative answer cached by a recursive resolver does not keep a user
 * who checked too early waiting for its TTL. The zone is found by asking a
 * recursive resolver for NS records from the name upward, no higher than
 * its registrable domain; when no zone is found that way, the recursive
 * resolver answers instead.
 *
 * An answer, NXDOMAIN included, is the domain's DNS. Anything else is a
 * DnsLookupException ("could not ask", `dns_error`, which never counts):
 * a timeout or error reaching the recursive resolver or the name servers,
 * SERVFAIL or REFUSED from either, and a zone whose name servers have no
 * IPv4 address. Finding the zone never swallows such an error and moves on
 * to a parent zone, whose servers would answer the name with a referral
 * that reads as "no record".
 *
 * One instance serves one check: zone lookups are cached on the instance,
 * never across checks, so a moved zone is seen at the next check.
 */
final class NetDnsResolver implements DnsResolver
{
    /** Name servers of a zone asked at most; one answering is enough. */
    private const MAX_NAME_SERVERS = 4;

    /** @var array<string, array<string, mixed>|null> Options of the authoritative resolver by queried name; null when the recursive one answers. */
    private array $authoritative = [];

    /** @var array<string, Resolver> netdns2 resolvers by their options, reused within the check. */
    private array $resolvers = [];

    /**
     * @param  (Closure(array<string, mixed>, string, string): list<RR>)|null  $transport  Asks one question with the
     *                                                                                     given resolver options and returns the answer section; tests replace the network with it.
     */
    public function __construct(
        private readonly CustomDomainPolicy $policy,
        private readonly CustomDomainNameParser $names,
        private readonly ?Closure $transport = null,
    ) {}

    public function txt(string $name): array
    {
        $values = [];

        foreach ($this->records($name, 'TXT') as $record) {
            if ($record instanceof TXT) {
                $values[] = implode('', array_map(static fn (Text $text): string => $text->value(), $record->text));
            }
        }

        return $values;
    }

    public function cname(string $name): ?string
    {
        foreach ($this->records($name, 'CNAME') as $record) {
            if ($record instanceof CNAME) {
                return self::normalize($record->cname->value());
            }
        }

        return null;
    }

    public function addresses(string $name): array
    {
        return self::addressesOf([...$this->records($name, 'A'), ...$this->records($name, 'AAAA')]);
    }

    public function caa(string $name): array
    {
        $records = [];

        foreach ($this->records($name, 'CAA') as $record) {
            if ($record instanceof CAA) {
                $records[] = new CaaRecordData($record->flags, strtolower($record->tag->value()), $record->value->value());
            }
        }

        return $records;
    }

    public function resolveAddresses(string $name): array
    {
        return self::addressesOf([
            ...$this->ask($this->recursive(), $name, 'A'),
            ...$this->ask($this->recursive(), $name, 'AAAA'),
        ]);
    }

    /**
     * Addresses of the A and AAAA records among `$records`, sorted, without duplicates.
     *
     * @param  list<RR>  $records
     * @return list<string>
     */
    private static function addressesOf(array $records): array
    {
        $addresses = [];

        foreach ($records as $record) {
            if ($record instanceof A || $record instanceof AAAA) {
                $addresses[] = $record->address->value();
            }
        }

        sort($addresses);

        return array_values(array_unique($addresses));
    }

    /**
     * Records of `$type` owned by `$name` itself; a CNAME answer for another
     * type is left out.
     *
     * @return list<RR>
     */
    private function records(string $name, string $type): array
    {
        $resolver = $this->authoritativeFor($name) ?? $this->recursive();

        return array_values(array_filter(
            $this->ask($resolver, $name, $type),
            static fn (RR $record): bool => $record->type->label() === $type && self::normalize((string) $record->name) === $name,
        ));
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<RR>
     *
     * @throws DnsLookupException
     */
    private function ask(array $options, string $name, string $type): array
    {
        try {
            if ($this->transport !== null) {
                return ($this->transport)($options, $name, $type);
            }

            return array_values($this->resolver($options)->query($name, $type)->answer);
        } catch (NetDnsException $exception) {
            if ($exception->getCode() === Code::NXDOMAIN->value) {
                return [];
            }

            throw new DnsLookupException("DNS {$type} {$name}: {$exception->getMessage()}", previous: $exception);
        }
    }

    /** @param  array<string, mixed>  $options */
    private function resolver(array $options): Resolver
    {
        return $this->resolvers[serialize($options)] ??= new Resolver($options);
    }

    /**
     * Options of a resolver that asks the authoritative name servers of the
     * zone `$name` is in, without recursion; null when no zone was found
     * from `$name` up to its registrable domain.
     *
     * @return array<string, mixed>|null
     *
     * @throws DnsLookupException
     */
    private function authoritativeFor(string $name): ?array
    {
        if (array_key_exists($name, $this->authoritative)) {
            return $this->authoritative[$name];
        }

        $registrable = $this->names->registrableDomain($name);
        $labels = explode('.', $name);

        // The zone cut is the closest name with NS records. A public suffix
        // (`ac.id`, a TLD) is never asked: its servers only refer onward.
        while (count($labels) >= 2) {
            $candidate = implode('.', $labels);
            $servers = $this->nameServerAddresses($candidate);

            if ($servers !== []) {
                return $this->authoritative[$name] = [
                    'nameservers' => $servers,
                    'recurse' => false,
                    'timeout' => $this->policy->dnsTimeoutSeconds(),
                ];
            }

            if ($candidate === $registrable) {
                break;
            }

            array_shift($labels);
        }

        return $this->authoritative[$name] = null;
    }

    /**
     * IPv4 addresses of the zone's name servers; empty when `$zone` is not
     * a zone (no NS records, or NXDOMAIN).
     *
     * @return list<string>
     *
     * @throws DnsLookupException When the NS question fails, or the zone has name servers but none could be resolved.
     */
    private function nameServerAddresses(string $zone): array
    {
        $records = array_values(array_filter(
            $this->ask($this->recursive(), $zone, 'NS'),
            static fn (RR $record): bool => $record instanceof NS && self::normalize((string) $record->name) === $zone,
        ));

        if ($records === []) {
            return [];
        }

        $addresses = [];
        $lastError = null;

        foreach (array_slice($records, 0, self::MAX_NAME_SERVERS) as $record) {
            try {
                foreach ($this->ask($this->recursive(), self::normalize($record->nsdname->value()), 'A') as $address) {
                    if ($address instanceof A) {
                        $addresses[] = $address->address->value();
                    }
                }
            } catch (DnsLookupException $exception) {
                $lastError = $exception;
            }
        }

        if ($addresses === []) {
            throw $lastError ?? new DnsLookupException("DNS NS {$zone}: no name server has an IPv4 address");
        }

        return array_values(array_unique($addresses));
    }

    /** @return array<string, mixed> */
    private function recursive(): array
    {
        $options = ['timeout' => $this->policy->dnsTimeoutSeconds()];
        $resolvers = $this->policy->resolvers();

        if ($resolvers !== []) {
            $options['nameservers'] = $resolvers;
        }

        return $options;
    }

    private static function normalize(string $name): string
    {
        return rtrim(strtolower($name), '.');
    }
}
