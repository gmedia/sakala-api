<?php

declare(strict_types=1);

namespace App\Data\Workspace;

use App\Enums\QuotaLevel;
use App\Enums\WorkspaceQuota;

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
    ) {}

    public function level(): ?QuotaLevel
    {
        return $this->used === null ? null : QuotaLevel::of($this->used, $this->limit);
    }
}
