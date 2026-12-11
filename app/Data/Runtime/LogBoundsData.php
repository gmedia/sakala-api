<?php

declare(strict_types=1);

namespace App\Data\Runtime;

final readonly class LogBoundsData
{
    /** Optional addition to protocol revision 4: the runtime log window of DeployProject. */
    public const RUNTIME_MAX_BYTES_PER_DAY = 'runtime_max_bytes_per_day';

    public function __construct(
        public int $max_line_length,
        public int $max_batch_lines,
        public int $max_total_bytes,
        /**
         * Runtime bytes the project may store per UTC day; set only while
         * runtime log search is on (RuntimeLogPolicy::dailyBytes()).
         */
        public ?int $runtime_max_bytes_per_day = null,
    ) {}

    /**
     * The bounds every deployment records as its effective limits.
     *
     * @return array{max_line_length: int, max_batch_lines: int, max_total_bytes: int}
     */
    public function toArray(): array
    {
        return [
            'max_line_length' => $this->max_line_length,
            'max_batch_lines' => $this->max_batch_lines,
            'max_total_bytes' => $this->max_total_bytes,
        ];
    }

    /**
     * `log_bounds` of DeployProject. `runtime_max_bytes_per_day` is present
     * only while runtime log search is on: an agent with the
     * `runtime-log-window` capability then gives its log followers their own
     * reporter without the lifetime cap; an agent without it ignores the
     * field and behaves as before.
     *
     * @return array{max_line_length: int, max_batch_lines: int, max_total_bytes: int, runtime_max_bytes_per_day?: int}
     */
    public function toPayload(): array
    {
        return [
            ...$this->toArray(),
            ...($this->runtime_max_bytes_per_day === null ? [] : [self::RUNTIME_MAX_BYTES_PER_DAY => $this->runtime_max_bytes_per_day]),
        ];
    }
}
