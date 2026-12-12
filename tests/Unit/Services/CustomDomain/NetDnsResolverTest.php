<?php

declare(strict_types=1);

use App\Services\CustomDomain\CustomDomainNameParser;
use App\Services\CustomDomain\CustomDomainPolicy;
use App\Services\CustomDomain\Dns\DnsLookupException;
use App\Services\CustomDomain\Dns\NetDnsResolver;
use NetDNS2\ENUM\Error;
use NetDNS2\Exception as NetDnsException;
use NetDNS2\RR;

/*
 * NetDnsResolver with the network replaced by a transport that answers from
 * a table. Keys are "recursive TYPE name" for the recursive resolver and
 * "@<first name server> TYPE name" for an authoritative one; a value is a
 * list of zone-file lines, or an Error to throw (a timeout, SERVFAIL,
 * NXDOMAIN). A question not in the table gets an empty answer, which is what
 * a server that only refers onward returns.
 */

/** The authoritative server of kampus.ac.id in these tests. */
const KAMPUS_NS_IP = '192.0.2.53';

/** A server of the `ac.id` suffix: it refers onward and never answers for a name under it. */
const SUFFIX_NS_IP = '198.51.100.1';

/**
 * @param  array<string, list<string>|Error>  $table
 * @param  list<string>  $asked  Filled with every question, in order.
 */
function tableResolver(array $table, array &$asked = []): NetDnsResolver
{
    $transport = static function (array $options, string $name, string $type) use ($table, &$asked): array {
        $server = ($options['recurse'] ?? true) === false ? '@'.$options['nameservers'][0] : 'recursive';
        $key = "{$server} {$type} {$name}";
        $asked[] = $key;
        $entry = $table[$key] ?? [];

        if ($entry instanceof Error) {
            throw new NetDnsException("fake {$entry->name}", $entry);
        }

        return array_map(static fn (string $line): RR => RR::fromString($line), $entry);
    };

    return new NetDnsResolver(app(CustomDomainPolicy::class), app(CustomDomainNameParser::class), $transport);
}

/** The delegation of kampus.ac.id, and of ac.id for the trap, as a recursive resolver sees them. */
function kampusDelegation(): array
{
    return [
        'recursive NS kampus.ac.id' => ['kampus.ac.id. 300 IN NS ns1.kampus.ac.id.'],
        'recursive A ns1.kampus.ac.id' => ['ns1.kampus.ac.id. 300 IN A '.KAMPUS_NS_IP],
        'recursive NS ac.id' => ['ac.id. 300 IN NS ns.pandi.id.'],
        'recursive A ns.pandi.id' => ['ns.pandi.id. 300 IN A '.SUFFIX_NS_IP],
    ];
}

test('records are asked from the zone\'s own name servers, and NXDOMAIN there is an empty answer', function (): void {
    $asked = [];
    $dns = tableResolver([
        ...kampusDelegation(),
        '@'.KAMPUS_NS_IP.' TXT _sakala.www.kampus.ac.id' => ['_sakala.www.kampus.ac.id. 300 IN TXT "sakala-verify=abc"'],
        '@'.KAMPUS_NS_IP.' CNAME www.kampus.ac.id' => Error::DNS_NXDOMAIN,
    ], $asked);

    expect($dns->txt('_sakala.www.kampus.ac.id'))->toBe(['sakala-verify=abc'])
        ->and($dns->cname('www.kampus.ac.id'))->toBeNull()
        ->and($asked)->toContain('@'.KAMPUS_NS_IP.' TXT _sakala.www.kampus.ac.id');
});

test('a failing NS question is "could not ask", never a step up to the suffix\'s servers', function (Error $error): void {
    $asked = [];
    $dns = tableResolver([...kampusDelegation(), 'recursive NS kampus.ac.id' => $error], $asked);

    expect(fn () => $dns->txt('_sakala.www.kampus.ac.id'))->toThrow(DnsLookupException::class);
    expect($asked)->not->toContain('recursive NS ac.id')
        ->and(collect($asked)->filter(static fn (string $key): bool => str_starts_with($key, '@'.SUFFIX_NS_IP)))->toBeEmpty();
})->with([
    'timeout reaching the resolver' => [Error::INT_FAILED_SOCKET],
    'SERVFAIL from the resolver' => [Error::DNS_SERVFAIL],
    'REFUSED' => [Error::DNS_REFUSED],
]);

test('name servers that cannot be resolved are "could not ask"', function (): void {
    $dns = tableResolver([...kampusDelegation(), 'recursive A ns1.kampus.ac.id' => Error::INT_FAILED_SOCKET]);

    expect(fn () => $dns->txt('_sakala.www.kampus.ac.id'))->toThrow(DnsLookupException::class);

    $ipv6Only = tableResolver([...kampusDelegation(), 'recursive A ns1.kampus.ac.id' => []]);

    expect(fn () => $ipv6Only->txt('_sakala.www.kampus.ac.id'))->toThrow(DnsLookupException::class, 'no name server has an IPv4 address');
});

test('a timeout or SERVFAIL from the authoritative server is "could not ask"', function (Error $error): void {
    $dns = tableResolver([...kampusDelegation(), '@'.KAMPUS_NS_IP.' TXT _sakala.www.kampus.ac.id' => $error]);

    expect(fn () => $dns->txt('_sakala.www.kampus.ac.id'))->toThrow(DnsLookupException::class);
})->with([
    'timeout' => [Error::INT_FAILED_SOCKET],
    'SERVFAIL' => [Error::DNS_SERVFAIL],
]);

test('finding the zone stops at the registrable domain; without one there the recursive resolver answers', function (): void {
    $asked = [];
    $table = kampusDelegation();
    unset($table['recursive NS kampus.ac.id']);
    $table['recursive TXT _sakala.www.kampus.ac.id'] = ['_sakala.www.kampus.ac.id. 300 IN TXT "sakala-verify=abc"'];
    $dns = tableResolver($table, $asked);

    expect($dns->txt('_sakala.www.kampus.ac.id'))->toBe(['sakala-verify=abc'])
        ->and($asked)->toBe([
            'recursive NS _sakala.www.kampus.ac.id',
            'recursive NS www.kampus.ac.id',
            'recursive NS kampus.ac.id',
            'recursive TXT _sakala.www.kampus.ac.id',
        ]);
});

test('a resolver that does not answer at all fails every question', function (): void {
    $dns = tableResolver([
        'recursive NS www.contoh.com' => Error::INT_FAILED_SOCKET,
        'recursive A edge.sakala.app' => Error::INT_FAILED_SOCKET,
    ]);

    expect(fn () => $dns->addresses('www.contoh.com'))->toThrow(DnsLookupException::class)
        ->and(fn () => $dns->resolveAddresses('edge.sakala.app'))->toThrow(DnsLookupException::class);
});
