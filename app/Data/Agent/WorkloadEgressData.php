<?php

declare(strict_types=1);

namespace App\Data\Agent;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * The last minute of heartbeat `metadata.workloads.egress`, added up per
 * project. The node reports one item per container address; an item that does
 * not follow the contract is left out, and a report whose minute cannot be
 * read is no report at all, so neither can fail a heartbeat.
 */
final readonly class WorkloadEgressData
{
    /** The agent sends at most 50. */
    private const MAX_ITEMS = 200;

    /** A "minute" longer than this would make its counts look higher than they are. */
    private const MAX_MINUTE_SECONDS = 75;

    /** The agent does not send a summary older than 150 seconds; the rest is for a slow delivery. */
    private const MAX_AGE_SECONDS = 600;

    /** A node clock may run ahead this much. Beyond it, a minute could seem to follow a decision it preceded. */
    private const MAX_CLOCK_AHEAD_SECONDS = 30;

    /** @param  array<string, EgressCountsData>  $projects  By lowercase project ID. */
    private function __construct(
        public CarbonImmutable $endedAt,
        public int $observedSeconds,
        public ?int $lostEvents,
        public array $projects,
        public int $dropped,
    ) {}

    public static function fromReport(mixed $report): ?self
    {
        $minute = is_array($report) ? ($report['last_minute'] ?? null) : null;
        $items = is_array($report) ? ($report['items'] ?? null) : null;

        if (! is_array($minute) || ! is_array($items)) {
            return null;
        }

        $startedAt = self::time($minute['started_at'] ?? null);
        $endedAt = self::time($minute['ended_at'] ?? null);
        $observed = $minute['observed_seconds'] ?? null;
        $lost = $minute['lost_events'] ?? null;

        if ($startedAt === null || $endedAt === null || ! is_int($observed) || $observed < 0
            || ($lost !== null && (! is_int($lost) || $lost < 0))) {
            return null;
        }

        $seconds = $endedAt->getTimestamp() - $startedAt->getTimestamp();
        $age = CarbonImmutable::now()->getTimestamp() - $endedAt->getTimestamp();

        if ($seconds <= 0 || $seconds > self::MAX_MINUTE_SECONDS || $observed > self::MAX_MINUTE_SECONDS
            || $age > self::MAX_AGE_SECONDS || $age < -self::MAX_CLOCK_AHEAD_SECONDS) {
            return null;
        }

        $projects = [];
        $dropped = max(0, count($items) - self::MAX_ITEMS);

        foreach (array_slice($items, 0, self::MAX_ITEMS) as $item) {
            $projectId = is_array($item) ? ($item['project_id'] ?? null) : null;
            $counts = is_array($item) ? EgressCountsData::fromReport($item['last_minute'] ?? null) : null;

            if (! is_string($projectId) || ! Str::isUuid($projectId) || $counts === null) {
                $dropped++;

                continue;
            }

            $projectId = mb_strtolower($projectId);
            $projects[$projectId] = isset($projects[$projectId]) ? $projects[$projectId]->plus($counts) : $counts;
        }

        return new self($endedAt, $observed, $lost, $projects, $dropped);
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        // A date in full: Carbon would also read "now" and "yesterday".
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc()->startOfSecond();
        } catch (Throwable) {
            return null;
        }
    }
}
