<?php

declare(strict_types=1);

namespace App\Actions\Usage;

use App\Enums\BucketStatus;
use App\Enums\DatabaseStatus;
use App\Enums\UsageStorageKind;
use App\Enums\ValkeyStatus;
use App\Models\AgentNodeCapacityHour;
use App\Models\AgentNodeStorageSample;
use App\Models\ManagedBucket;
use App\Models\ManagedDatabase;
use App\Models\ManagedValkey;
use App\Models\WorkspaceStorageSample;
use App\Services\Usage\UsagePolicy;
use App\Support\Database\TransactionRetry;
use App\Support\Formatting\ByteSize;
use App\Support\Usage\WorkspaceRows;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Samples once an hour what every workspace stores, from the latest sizes its
 * nodes reported, and what the API and the node each count per node. Sizes
 * are only kept as a latest value, so an hour without a sample is lost: it
 * lowers the day's storage coverage.
 *
 * The first insert decides who samples the hour. A second run waits for it
 * on the primary key and then does nothing.
 */
final class SnapshotStorageUsageAction
{
    /** Whether this call took the hour's snapshot. */
    public function handle(): bool
    {
        $now = CarbonImmutable::now()->utc();
        $hour = $now->startOfHour();

        return DB::transaction(function () use ($now, $hour): bool {
            $model = new WorkspaceStorageSample;
            $taken = DB::table('usage_storage_snapshots')->insertOrIgnore([
                'hour' => $model->fromDateTime($hour),
                'taken_at' => $model->fromDateTime($now),
            ]);

            if ($taken === 0) {
                return false;
            }

            $databases = ManagedDatabase::query()
                ->whereIn('status', [...DatabaseStatus::provisionedCases(), DatabaseStatus::Deleting])
                ->get(['id', 'workspace_id', 'node_id', 'size_bytes', 'size_checked_at', 'created_at'])
                ->map(fn (ManagedDatabase $database): array => $this->reading($database->workspace_id, $database->node_id, $database->size_bytes, $database->size_checked_at, $database->created_at, $now));
            $buckets = ManagedBucket::query()
                ->whereIn('status', [...BucketStatus::provisionedCases(), BucketStatus::Deleting])
                ->get(['id', 'workspace_id', 'node_id', 'size_bytes', 'usage_checked_at', 'created_at'])
                ->map(fn (ManagedBucket $bucket): array => $this->reading($bucket->workspace_id, $bucket->node_id, $bucket->size_bytes, $bucket->usage_checked_at, $bucket->created_at, $now));
            $valkeys = ManagedValkey::query()
                ->whereIn('status', [...ValkeyStatus::provisionedCases(), ValkeyStatus::Deleting])
                ->get(['id', 'workspace_id', 'node_id', 'used_memory_bytes', 'usage_checked_at', 'reserved_maxmemory_mb', 'created_at']);

            $this->storeWorkspaces($model->fromDateTime($hour), [
                UsageStorageKind::Database->value => $databases,
                UsageStorageKind::Bucket->value => $buckets,
                UsageStorageKind::ValkeyUsed->value => $valkeys
                    ->map(fn (ManagedValkey $valkey): array => $this->reading($valkey->workspace_id, $valkey->node_id, $valkey->used_memory_bytes, $valkey->usage_checked_at, $valkey->created_at, $now)),
                UsageStorageKind::ValkeyReserved->value => $valkeys
                    ->map(fn (ManagedValkey $valkey): array => $this->reading($valkey->workspace_id, $valkey->node_id, $valkey->reserved_maxmemory_mb * ByteSize::BYTES_PER_MEGABYTE, $now, $valkey->created_at, $now)),
            ]);
            $this->storeNodes($hour, $databases, $buckets);

            return true;
        }, TransactionRetry::ATTEMPTS);
    }

    /**
     * A resource's size now: 0 while a new one waits for its first reading,
     * null when the reading is missing or too old to say anything about now.
     *
     * @return array{workspace_id: string|null, node_id: string, bytes: int|null}
     */
    private function reading(?string $workspaceId, string $nodeId, ?int $bytes, ?CarbonInterface $checkedAt, ?CarbonInterface $createdAt, CarbonImmutable $now): array
    {
        $oldest = $now->subSeconds(UsagePolicy::STORAGE_STALE_AFTER_SECONDS);

        return [
            'workspace_id' => $workspaceId,
            'node_id' => $nodeId,
            'bytes' => match (true) {
                $checkedAt === null => $createdAt !== null && $createdAt->greaterThanOrEqualTo($oldest) ? 0 : null,
                $checkedAt->lessThan($oldest) => null,
                default => $bytes,
            },
        ];
    }

    /**
     * One row per workspace and kind. A resource whose workspace is gone
     * (its account was deleted while the node still drops it) belongs to
     * nobody.
     *
     * @param  array<string, Collection<int, array{workspace_id: string|null, node_id: string, bytes: int|null}>>  $readings  By UsageStorageKind value.
     */
    private function storeWorkspaces(string $hour, array $readings): void
    {
        $rows = [];

        foreach ($readings as $kind => $ofKind) {
            foreach ($ofKind->whereNotNull('workspace_id')->groupBy('workspace_id') as $workspaceId => $owned) {
                $rows[] = [
                    'workspace_id' => (string) $workspaceId,
                    'kind' => $kind,
                    'hour' => $hour,
                    'bytes' => self::total($owned),
                ];
            }
        }

        $existing = WorkspaceRows::lockExisting(array_column($rows, 'workspace_id'));

        foreach (array_chunk(array_values(array_filter($rows, static fn (array $row): bool => isset($existing[$row['workspace_id']]))), WorkspaceRows::BATCH_SIZE) as $chunk) {
            WorkspaceStorageSample::query()->insert($chunk);
        }
    }

    /**
     * Per node: the sizes the API knows next to the total the node listed
     * itself this hour, which includes those the API does not know.
     *
     * @param  Collection<int, array{workspace_id: string|null, node_id: string, bytes: int|null}>  $databases
     * @param  Collection<int, array{workspace_id: string|null, node_id: string, bytes: int|null}>  $buckets
     */
    private function storeNodes(CarbonImmutable $hour, Collection $databases, Collection $buckets): void
    {
        $reported = AgentNodeCapacityHour::query()->where('hour', $hour)->get()->keyBy('agent_node_id');
        $rows = [];

        foreach ([
            [UsageStorageKind::Database, $databases, $reported->map(static fn (AgentNodeCapacityHour $node): ?int => $node->database_bytes)],
            [UsageStorageKind::Bucket, $buckets, $reported->map(static fn (AgentNodeCapacityHour $node): ?int => $node->bucket_bytes)],
        ] as [$kind, $readings, $totals]) {
            $attributed = $readings->groupBy('node_id')->map(static fn (Collection $onNode): ?int => self::total($onNode));
            $totals = $totals->filter(static fn (?int $bytes): bool => $bytes !== null);

            foreach ($attributed->keys()->merge($totals->keys())->unique() as $nodeId) {
                $rows[] = [
                    'agent_node_id' => (string) $nodeId,
                    'kind' => $kind->value,
                    'hour' => (new AgentNodeStorageSample)->fromDateTime($hour),
                    'attributed_bytes' => $attributed->has($nodeId) ? $attributed->get($nodeId) : 0,
                    'reported_bytes' => $totals->get($nodeId),
                ];
            }
        }

        AgentNodeStorageSample::query()->insert($rows);
    }

    /**
     * Null when one size is unknown: a partial sum would read as shrinking.
     *
     * @param  Collection<int, array{workspace_id: string|null, node_id: string, bytes: int|null}>  $readings
     */
    private static function total(Collection $readings): ?int
    {
        $bytes = $readings->pluck('bytes');

        return $bytes->containsStrict(null) ? null : (int) $bytes->sum();
    }
}
