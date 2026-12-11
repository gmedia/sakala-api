<?php

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Data\Deployment\RuntimeLogWindowData;
use App\Enums\AgentCommandType;
use App\Models\AgentCommand;
use App\Models\ProjectProcess;
use App\Support\Formatting\ByteSize;
use Carbon\CarbonImmutable;

/**
 * The fixed rules and the configurable limits of runtime log search: which
 * stored line is a runtime line, how many runtime bytes a project may keep
 * per UTC day, how long they are kept, and how wide one search may be. Only
 * this class decides those; the ingest, the prune, and the search read it.
 */
final class RuntimeLogPolicy
{
    /**
     * Prefix the agent puts in front of every line its log follower ships
     * (`docker logs --follow`). A wire contract, pinned in AGENT_API.md and by
     * an agent test.
     */
    public const RUNTIME_PREFIX = '[runtime] ';

    /** User-Agent of the agent's uptime probe; lines containing it are hidden from search by default. */
    public const PROBE_MARKER = 'sakala-uptime';

    /** Runtime bytes one project may store per UTC day: 4 MiB. */
    public const DEFAULT_DAILY_BYTES = 4 * ByteSize::BYTES_PER_MEGABYTE;

    /** Milliseconds one search may run before it answers LOG_SEARCH_TOO_BROAD. */
    public const DEFAULT_SEARCH_TIMEOUT_MS = 5000;

    /** The widest window one search may cover, in days. */
    public const MAX_WINDOW_DAYS = 7;

    /** The window of a search without `since`: this many hours before `until`. */
    public const DEFAULT_WINDOW_HOURS = 24;

    /** The window LOG_SEARCH_TOO_BROAD suggests trying instead, in hours. */
    public const SUGGESTED_WINDOW_HOURS = 24;

    /** Lines per search page when `per_page` is absent. */
    public const DEFAULT_PER_PAGE = 100;

    /** The most lines one search page returns. */
    public const MAX_PER_PAGE = 200;

    /** The longest search term, in characters. */
    public const MAX_QUERY_LENGTH = 200;

    /** The answer to a search cursor the endpoint did not hand out. */
    public const INVALID_CURSOR_MESSAGE = 'Cursor tidak valid. Mulai lagi dari halaman pertama.';

    /** Daily usage rows are kept one day longer than the lines they count. */
    public const USAGE_DAYS_KEPT_AFTER_RETENTION = 1;

    /**
     * The line stored once per project and UTC day when the budget is
     * reached. UTC midnight is 07.00 WIB, when the next day's budget starts.
     */
    private const CAP_NOTICE = '[sakala] Log runtime proyek ini mencapai batas %s hari ini. Baris berikutnya tidak disimpan sampai 07.00 WIB.';

    private const DAY_FORMAT = 'Y-m-d';

    public static function enabled(): bool
    {
        return config('sakala.runtime_log_search.enabled') === true;
    }

    /**
     * Whether a reported line is a runtime line: the output of a running
     * container that the deploy command's follower ships, not the build, the
     * release command, or a job.
     */
    public static function isRuntimeLine(AgentCommand $command, ?string $process, string $message): bool
    {
        return $command->type === AgentCommandType::DeployProject
            && $process !== ProjectProcess::JOB_PROCESS
            && str_starts_with($message, self::RUNTIME_PREFIX);
    }

    public function dailyBytes(): int
    {
        return self::positiveOr('sakala.runtime_log_search.daily_bytes', self::DEFAULT_DAILY_BYTES);
    }

    public function searchTimeoutMs(): int
    {
        return self::positiveOr('sakala.runtime_log_search.timeout_ms', self::DEFAULT_SEARCH_TIMEOUT_MS);
    }

    /** Days runtime lines are kept, rolling: the same retention as every other log. */
    public function retentionDays(): int
    {
        return self::positiveOr('sakala.pilot_limits.log_retention_days', self::MAX_WINDOW_DAYS);
    }

    /** The UTC day a runtime line counts against, as stored in project_runtime_log_days. */
    public function day(?CarbonImmutable $at = null): string
    {
        return ($at ?? CarbonImmutable::now())->utc()->format(self::DAY_FORMAT);
    }

    /**
     * The window a search covers: `until` defaults to now, `since` to
     * DEFAULT_WINDOW_HOURS before `until`, and `since` is moved up to the
     * oldest line still kept. Clamping comes first, so a client asking for
     * "the last 7 days" by its own clock is not refused for a skew of a few
     * seconds.
     */
    public function window(?CarbonImmutable $since, ?CarbonImmutable $until): RuntimeLogWindowData
    {
        $now = CarbonImmutable::now();
        $until ??= $now;
        $since ??= $until->subHours(self::DEFAULT_WINDOW_HOURS);

        return new RuntimeLogWindowData(
            since: $since->max($now->subDays($this->retentionDays())),
            until: $until,
        );
    }

    /** Whether a window is wider than MAX_WINDOW_DAYS. */
    public function isTooWide(RuntimeLogWindowData $window): bool
    {
        return $window->since->addDays(self::MAX_WINDOW_DAYS)->lessThan($window->until);
    }

    public function capNotice(): string
    {
        return sprintf(self::CAP_NOTICE, ByteSize::format($this->dailyBytes()));
    }

    private static function positiveOr(string $key, int $default): int
    {
        $value = config($key);

        return max(1, filled($value) ? (int) $value : $default);
    }
}
