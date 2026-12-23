<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Workspace;

use App\Data\Workspace\QuotaGaugeData;
use App\Enums\QuotaLevel;
use App\Enums\WorkspaceQuota;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property list<QuotaGaugeData> $resource
 */
final class WorkspaceQuotasResource extends JsonResource
{
    private string $workspaceId = '';

    /** @param  list<QuotaGaugeData>  $gauges */
    public static function of(string $workspaceId, array $gauges): self
    {
        $resource = new self($gauges);
        $resource->workspaceId = $workspaceId;

        return $resource;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            /** @var string */
            'workspace_id' => $this->workspaceId,
            /**
             * Share of a limit, in percent, from which `level` is `warning`.
             *
             * @var int
             */
            'warning_percent' => QuotaLevel::WARNING_PERCENT,
            /**
             * One entry per quota, always all thirteen of the workspace itself, then `bucket_usage` for each bucket and
             * `valkey_usage` for each Valkey store, with that `resource` (`null` for the others).
             *
             * `unit` is `count` or `bytes`. `used` is `null` for a bucket or store its node has not measured yet.
             * `limit` is `null` when there is no limit and `0` when the workspace may have none. `level` is `warning`
             * from `warning_percent`, `reached` at the limit or above, and `null` below, without a limit, or when
             * nothing is used. `bucket_allocation` and `valkey_allocation` are what is reserved, not what is stored.
             *
             * @var list<array{quota: WorkspaceQuota, unit: 'count'|'bytes', used: int|null, limit: int|null, level: QuotaLevel|null, resource: array{id: string, name: string}|null}>
             */
            'quotas' => array_map(static fn (QuotaGaugeData $gauge): array => [
                'quota' => $gauge->quota,
                'unit' => $gauge->quota->isBytes() ? 'bytes' : 'count',
                'used' => $gauge->used,
                'limit' => $gauge->limit,
                'level' => $gauge->level(),
                'resource' => $gauge->resourceId === null ? null : [
                    'id' => $gauge->resourceId,
                    'name' => (string) $gauge->resourceName,
                ],
            ], $this->resource),
        ];
    }
}
