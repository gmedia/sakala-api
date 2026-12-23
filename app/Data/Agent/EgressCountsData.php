<?php

declare(strict_types=1);

namespace App\Data\Agent;

/** New outbound connections in one minute: of one container as the node counted them, or of a project once added up. */
final readonly class EgressCountsData
{
    /** Ports one container lists (`top_dst_ports`), and how many are kept per project. */
    public const MAX_TOP_PORTS = 5;

    /** Protocols the node names. */
    private const PROTOCOLS = ['tcp', 'udp', 'other'];

    /** HTTP, HTTPS (also as QUIC), and DNS: where ordinary apps reach many different addresses. */
    private const ORDINARY_PORTS = [80, 443, 53];

    /** The TCP and UDP forms of ORDINARY_PORTS that a list may leave out. */
    private const ORDINARY_PORT_FORMS = 6;

    private const MAX_PORT = 65535;

    /** Far beyond a node's connection table; keeps sums inside a signed 64-bit integer. */
    private const MAX_COUNT = 1_000_000_000_000;

    /** @param  list<array{protocol: string, port: int, new_conns: int}>  $topPorts  Most connections first. */
    private function __construct(
        public int $containers,
        public int $newConns,
        public int $ips,
        public int $pairs,
        public int $ports,
        public int $offWebPairs,
        public bool $capped,
        public array $topPorts,
    ) {}

    /** Null for anything the contract does not allow, so a doubtful count never speaks against a project. */
    public static function fromReport(mixed $counts): ?self
    {
        if (! is_array($counts) || ! is_bool($counts['distinct_capped'] ?? null)) {
            return null;
        }

        $newConns = self::count($counts['new_conns'] ?? null);
        $ips = self::count($counts['distinct_dst_ips'] ?? null);
        $pairs = self::count($counts['distinct_dst_pairs'] ?? null);
        $ports = self::count($counts['distinct_dst_ports'] ?? null);
        $topPorts = self::topPorts($counts['top_dst_ports'] ?? null);

        if ($newConns === null || $ips === null || $pairs === null || $ports === null || $topPorts === null
            || $pairs > $newConns || $ips > $pairs || $ports > $pairs
            || array_sum(array_column($topPorts, 'new_conns')) > $newConns) {
            return null;
        }

        return new self(1, $newConns, $ips, $pairs, $ports, self::offWebPairs($newConns, $pairs, $ports, $topPorts), $counts['distinct_capped'], $topPorts);
    }

    /**
     * Containers added up. Two of them may reach the same destination, which
     * the counts cannot tell, so $offWebPairs stays the highest of one
     * container: it can get a project suspended, and replicas that each reach
     * the same hundred hosts are not a scan of hundreds.
     */
    public function plus(self $other): self
    {
        $merged = [];

        foreach ([...$this->topPorts, ...$other->topPorts] as $port) {
            $key = $port['protocol'].'/'.$port['port'];
            $merged[$key] = [...$port, 'new_conns' => $port['new_conns'] + ($merged[$key]['new_conns'] ?? 0)];
        }

        usort($merged, static fn (array $a, array $b): int => $b['new_conns'] <=> $a['new_conns']);

        return new self(
            $this->containers + $other->containers,
            $this->newConns + $other->newConns,
            $this->ips + $other->ips,
            $this->pairs + $other->pairs,
            $this->ports + $other->ports,
            max($this->offWebPairs, $other->offWebPairs),
            $this->capped || $other->capped,
            array_slice($merged, 0, self::MAX_TOP_PORTS),
        );
    }

    /**
     * At least how many of the pairs were not on an ordinary port. Each such
     * pair took at least one connection, so there are no more ordinary pairs
     * than connections to ordinary ports; what is left of the pairs is
     * elsewhere. An ordinary port missing from a full list had at most as many
     * connections as the last one listed.
     *
     * @param  list<array{protocol: string, port: int, new_conns: int}>  $topPorts
     */
    private static function offWebPairs(int $newConns, int $pairs, int $ports, array $topPorts): int
    {
        $ordinary = array_filter($topPorts, static fn (array $port): bool => in_array($port['port'], self::ORDINARY_PORTS, true));
        $conns = array_sum(array_column($ordinary, 'new_conns'));

        if (count($topPorts) === self::MAX_TOP_PORTS) {
            $unlisted = min(max(0, self::ORDINARY_PORT_FORMS - count($ordinary)), max(0, $ports - count($topPorts)));
            $conns += min($unlisted * $topPorts[self::MAX_TOP_PORTS - 1]['new_conns'], $newConns - array_sum(array_column($topPorts, 'new_conns')));
        }

        return max(0, $pairs - $conns);
    }

    /** @return list<array{protocol: string, port: int, new_conns: int}>|null */
    private static function topPorts(mixed $items): ?array
    {
        if (! is_array($items) || count($items) > self::MAX_TOP_PORTS) {
            return null;
        }

        $ports = [];

        foreach ($items as $item) {
            $port = is_array($item) ? self::count($item['port'] ?? null) : null;
            $conns = is_array($item) ? self::count($item['new_conns'] ?? null) : null;
            $protocol = is_array($item) ? ($item['protocol'] ?? null) : null;

            if ($port === null || $port > self::MAX_PORT || $conns === null || ! is_string($protocol) || ! in_array($protocol, self::PROTOCOLS, true)) {
                return null;
            }

            $ports[] = ['protocol' => $protocol, 'port' => $port, 'new_conns' => $conns];
        }

        usort($ports, static fn (array $a, array $b): int => $b['new_conns'] <=> $a['new_conns']);

        return $ports;
    }

    private static function count(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 && $value <= self::MAX_COUNT ? $value : null;
    }
}
