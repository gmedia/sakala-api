<?php

declare(strict_types=1);

use App\Data\Agent\EgressCountsData;
use App\Enums\AbuseDetectorRule;
use App\Services\Abuse\EgressClassifier;
use Carbon\CarbonImmutable;

/** @param  list<int|null>  $offWeb  Off-web pairs per minute, oldest first; null is a missing minute. */
function classifyOffWeb(array $offWeb): ?AbuseDetectorRule
{
    $minutes = [];

    foreach ($offWeb as $i => $pairs) {
        if ($pairs !== null) {
            $minutes[] = egressMinute(CarbonImmutable::parse('2026-12-25T09:00:00Z')->addMinutes($i), offWeb: $pairs);
        }
    }

    return (new EgressClassifier)->classify($minutes)?->rule;
}

test('ordinary apps have almost no destinations outside the web ports, however busy', function (array $counts, int $atMost): void {
    expect(EgressCountsData::fromReport($counts)?->offWebPairs)->toBeLessThanOrEqual($atMost);
})->with([
    'crawler: 600 pages a minute on 25 sites' => [fn () => egressCounts(660, 28, 30, 3, [443 => 580, 80 => 20, 'udp/53' => 60]), 0],
    'link checker: 550 hosts a minute' => [fn () => egressCounts(600, 551, 551, 3, [443 => 500, 80 => 50, 'udp/53' => 50]), 0],
    'link checker without a rate limit' => [fn () => egressCounts(6000, 2001, 2048, 3, [443 => 5000, 80 => 500, 'udp/53' => 500], true), 0],
    'webhook sender: 200 receivers, 12 of them on odd ports' => [fn () => egressCounts(600, 201, 201, 10, [443 => 540, 'udp/53' => 40, 8443 => 5, 3000 => 5, 8080 => 4]), 20],
    'API client: a new connection per call, and a database' => [fn () => egressCounts(3000, 9, 10, 4, [5432 => 1800, 443 => 1100, 'udp/53' => 90, 6379 => 10]), 0],
    'crawler that also opens a database connection per page' => [fn () => egressCounts(1300, 402, 402, 3, [5432 => 650, 443 => 600, 'udp/53' => 50]), 0],
]);

test('a scan is nearly all destinations outside the web ports', function (array $counts, int $atLeast): void {
    expect(EgressCountsData::fromReport($counts)?->offWebPairs)->toBeGreaterThanOrEqual($atLeast);
})->with([
    'ports of one host, at the rate limit' => [fn () => scanCounts(), 590],
    'ports of one host, unlimited' => [fn () => egressCounts(6120, 1, 2048, 2048, [22 => 6, 80 => 6, 443 => 6, 3306 => 6, 5432 => 6], true), 2000],
    'one port across a network, at the rate limit' => [fn () => egressCounts(600, 600, 600, 1, [22 => 600]), 600],
    'five ports across a network, next to two lookups' => [fn () => egressCounts(602, 121, 601, 6, [22 => 120, 23 => 120, 3389 => 120, 5900 => 120, 6379 => 120]), 595],
]);

test('counts that contradict each other are not used', function (array $change): void {
    expect(EgressCountsData::fromReport([...scanCounts(), ...$change]))->toBeNull();
})->with([
    'more pairs than connections' => [['distinct_dst_pairs' => 601]],
    'more addresses than pairs' => [['distinct_dst_ips' => 601]],
    'a string' => [['new_conns' => '600']],
    'a negative number' => [['new_conns' => -1]],
    'a number no node reaches' => [['new_conns' => PHP_INT_MAX]],
    'six ports' => [['top_dst_ports' => array_fill(0, 6, ['protocol' => 'tcp', 'port' => 1, 'new_conns' => 1])]],
    'a port out of range' => [['top_dst_ports' => [['protocol' => 'tcp', 'port' => 65536, 'new_conns' => 1]]]],
    'an unknown protocol' => [['top_dst_ports' => [['protocol' => 'sctp', 'port' => 1, 'new_conns' => 1]]]],
    'ports with more connections than there were' => [['top_dst_ports' => [['protocol' => 'tcp', 'port' => 1, 'new_conns' => 601]]]],
    'no cap flag' => [['distinct_capped' => null]],
]);

test('severe needs three minutes in a row, one of which may be missing', function (array $offWeb, ?AbuseDetectorRule $rule): void {
    expect(classifyOffWeb($offWeb))->toBe($rule);
})->with([
    'three in a row' => [[300, 300, 300], AbuseDetectorRule::ScanSevere],
    'one missing' => [[300, null, 300, 300], AbuseDetectorRule::ScanSevere],
    'two missing' => [[300, null, 300, null, 300], AbuseDetectorRule::ScanSuspect],
    'two missing in a row' => [[300, null, null, 300, 300], AbuseDetectorRule::ScanSuspect],
    'a quiet minute in between' => [[300, 100, 300, 300], AbuseDetectorRule::ScanSuspect],
    'just under' => [[299, 299, 299], AbuseDetectorRule::ScanSuspect],
    'one short burst' => [[300], AbuseDetectorRule::ScanSuspect],
    'over by now' => [[300, 300, 300, 10], null],
    'nothing' => [[], null],
]);

test('an incomplete minute is no proof of quiet, and a severe one counts even so', function (): void {
    $at = CarbonImmutable::parse('2026-12-25T09:00:00Z');
    $classify = fn (array $second): ?AbuseDetectorRule => (new EgressClassifier)->classify([
        egressMinute($at, offWeb: 300),
        egressMinute($at->addMinute(), ...$second),
        egressMinute($at->addMinutes(2), offWeb: 300),
        egressMinute($at->addMinutes(3), offWeb: 300),
    ])?->rule;

    expect($classify(['offWeb' => 50, 'observed' => 20]))->toBe(AbuseDetectorRule::ScanSevere)
        ->and($classify(['offWeb' => 50, 'lost' => 40]))->toBe(AbuseDetectorRule::ScanSevere)
        ->and($classify(['offWeb' => 50, 'lost' => null]))->toBe(AbuseDetectorRule::ScanSevere)
        ->and($classify(['offWeb' => 300, 'observed' => 30, 'lost' => 900]))->toBe(AbuseDetectorRule::ScanSevere)
        ->and($classify(['offWeb' => 50]))->toBe(AbuseDetectorRule::ScanSuspect);
});

test('suspect needs two minutes of the last five', function (array $minutes, ?AbuseDetectorRule $rule): void {
    $at = CarbonImmutable::parse('2026-12-25T09:00:00Z');

    expect((new EgressClassifier)->classify(array_map(
        static fn (int $minute, array $counts) => egressMinute($at->addMinutes($minute), ...$counts),
        array_keys($minutes),
        $minutes,
    ))?->rule)->toBe($rule);
})->with([
    'pairs' => [[0 => ['pairs' => 200], 4 => ['pairs' => 200]], AbuseDetectorRule::ScanSuspect],
    'addresses' => [[0 => ['pairs' => 100, 'ips' => 100], 1 => ['pairs' => 100, 'ips' => 100]], AbuseDetectorRule::ScanSuspect],
    'too far apart' => [[0 => ['pairs' => 200], 5 => ['pairs' => 200]], null],
    'once' => [[0 => ['pairs' => 299]], null],
    'just under' => [[0 => ['pairs' => 199, 'ips' => 49], 1 => ['pairs' => 199, 'ips' => 49]], null],
]);

test('fan-out needs half an hour, of which three minutes may be missing', function (int $minutes, ?AbuseDetectorRule $rule): void {
    $at = CarbonImmutable::parse('2026-12-25T09:00:00Z');

    expect((new EgressClassifier)->classify(array_map(
        static fn (int $minute) => egressMinute($at->addMinutes($minute), pairs: 60, ips: 50),
        range(30 - $minutes, 29),
    ))?->rule)->toBe($rule);
})->with([
    [27, AbuseDetectorRule::FanoutSustained],
    [26, null],
]);

test('an empty or senseless threshold means the default', function (mixed $value): void {
    config(['sakala.abuse_detectors.egress.severe_off_web_pairs' => $value]);

    expect(classifyOffWeb([299, 299, 299]))->toBe(AbuseDetectorRule::ScanSuspect);
})->with(['', '0', '-5', 'banyak']);
