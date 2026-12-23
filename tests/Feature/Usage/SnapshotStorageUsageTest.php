<?php

declare(strict_types=1);

use App\Actions\Usage\SnapshotStorageUsageAction;
use App\Data\Agent\DatabaseSizesData;
use App\Enums\DatabaseStatus;
use App\Enums\UsageStorageKind;
use App\Models\AgentNodeStorageSample;
use App\Models\ManagedBucket;
use App\Models\ManagedDatabase;
use App\Models\ManagedValkey;
use App\Models\User;
use App\Models\WorkspaceStorageSample;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sakala.usage_metering.enabled' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-12-22 10:05:00', 'UTC'));
    $this->node = databaseNode();
    $this->workspace = teamWorkspace(User::factory()->create());
});

function storedBytes(UsageStorageKind $kind): array
{
    return WorkspaceStorageSample::query()->where('kind', $kind)->orderBy('hour')->pluck('bytes')->all();
}

function snapshotDatabase(array $attributes = []): ManagedDatabase
{
    return databaseIn(test()->workspace, test()->node, ['size_bytes' => 100, 'size_checked_at' => now()->subMinute(), 'created_at' => now()->subDay(), ...$attributes]);
}

test('sizes are summed per workspace and kind, once an hour', function (): void {
    snapshotDatabase();
    snapshotDatabase(['size_bytes' => 50, 'status' => DatabaseStatus::Locked]);
    ManagedBucket::factory()->create(['workspace_id' => $this->workspace->id, 'size_bytes' => 7, 'usage_checked_at' => now()]);
    ManagedValkey::factory()->inWorkspace($this->workspace)->size(64)->create(['used_memory_bytes' => 3, 'usage_checked_at' => now()]);

    expect(app(SnapshotStorageUsageAction::class)->handle())->toBeTrue()
        ->and(app(SnapshotStorageUsageAction::class)->handle())->toBeFalse()
        ->and(storedBytes(UsageStorageKind::Database))->toBe([150])
        ->and(storedBytes(UsageStorageKind::Bucket))->toBe([7])
        ->and(storedBytes(UsageStorageKind::ValkeyUsed))->toBe([3])
        ->and(storedBytes(UsageStorageKind::ValkeyReserved))->toBe([64 * 1048576]);

    $this->travel(1)->hours();
    expect(app(SnapshotStorageUsageAction::class)->handle())->toBeTrue()
        ->and(DB::table('usage_storage_snapshots')->count())->toBe(2);
});

test('a stale size makes the hour unknown, a new resource without a reading does not', function (): void {
    snapshotDatabase();
    snapshotDatabase(['size_bytes' => null, 'size_checked_at' => null, 'created_at' => now()->subMinute()]);
    app(SnapshotStorageUsageAction::class)->handle();

    $this->travel(1)->hours();
    ManagedDatabase::query()->whereNotNull('size_bytes')->update(['size_checked_at' => now()]);
    app(SnapshotStorageUsageAction::class)->handle();

    expect(storedBytes(UsageStorageKind::Database))->toBe([100, null]);
});

test('each sample goes to the workspace that owns the resource in that hour', function (): void {
    $database = snapshotDatabase();
    app(SnapshotStorageUsageAction::class)->handle();
    $other = teamWorkspace(User::factory()->create());
    $this->travel(1)->hours();
    $database->update(['workspace_id' => $other->id, 'size_checked_at' => now()]);
    app(SnapshotStorageUsageAction::class)->handle();

    expect(WorkspaceStorageSample::query()->orderBy('hour')->pluck('workspace_id')->all())->toBe([$this->workspace->id, $other->id]);
});

test('per node, what the API knows is kept next to what the node listed', function (): void {
    snapshotDatabase();
    // Its workspace is gone while the node still drops it: known, but nobody's.
    snapshotDatabase(['workspace_id' => null, 'size_bytes' => 5, 'status' => DatabaseStatus::Deleting]);
    usageHeartbeat($this->node, databases: new DatabaseSizesData(['p_unknown' => 125]));

    app(SnapshotStorageUsageAction::class)->handle();

    expect(AgentNodeStorageSample::query()->sole())
        ->kind->toBe(UsageStorageKind::Database)
        ->attributed_bytes->toBe(105)
        ->reported_bytes->toBe(125)
        ->and(storedBytes(UsageStorageKind::Database))->toBe([100]);
});
