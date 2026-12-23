<?php

declare(strict_types=1);

namespace App\Data\Workspace;

use App\Enums\QuotaLevel;
use App\Enums\WorkspaceQuota;
use App\Support\Formatting\ByteSize;

/** What is used now of one limit. */
final readonly class QuotaGaugeData
{
    public function __construct(
        public WorkspaceQuota $quota,
        /** Null for a bucket or store its node has not measured yet: unknown, not zero. */
        public ?int $used,
        /** Null: no limit. */
        public ?int $limit,
        /** The bucket or Valkey store, for a quota of its own. */
        public ?string $resourceId = null,
        public ?string $resourceName = null,
        /** A Valkey cache store runs full and evicts, so being full is no news. */
        public bool $fillsByDesign = false,
    ) {}

    public function level(): ?QuotaLevel
    {
        return $this->used === null ? null : QuotaLevel::of($this->used, $this->limit);
    }

    /** For example "container berjalan" or "isi bucket foto". */
    public function label(): string
    {
        return $this->quota->label().($this->resourceName === null ? '' : ' '.$this->resourceName);
    }

    /** For example "proyek 4 dari 5" or "isi bucket foto 205 MB dari 256 MB". */
    public function describe(): string
    {
        $figure = fn (?int $value): string => $this->quota->isBytes() ? ByteSize::format($value ?? 0) : (string) $value;

        return "{$this->label()} {$figure($this->used)} dari {$figure($this->limit)}";
    }
}
