<?php

declare(strict_types=1);

use App\Models\AgentNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Counts the queries one admin node list request makes.
 */
function adminNodeListQueryCount(User $admin): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    test()->actingAs($admin, 'web')->getJson('/api/v1/admin/agents')->assertOk();

    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

test('a heartbeat reaches the admin node capacity unchanged', function (): void {
    $this->freezeSecond();
    $node = idleSleepNode();
    $payload = heartbeatPayload(['metadata' => ['workloads' => [AgentNode::MAXIMUM_ACTIVE_WORKLOADS_METADATA_KEY => 20]]]);

    $this->withHeaders(idleSleepHeaders($node))
        ->postJson('/api/agent/v1/heartbeat', $payload)
        ->assertOk();

    $expected = [
        'memory_total_bytes' => 8589934592,
        'memory_available_bytes' => 4294967296,
        'active_workloads' => 2,
        'maximum_active_workloads' => 20,
        'free_workload_slots' => 18,
        'cpu_total' => 4,
        'cpu_load_1m' => 0.42,
        'disk_total_bytes' => 107374182400,
        'disk_available_bytes' => 53687091200,
        'disk_minimum_free_bytes' => 2147483648,
        'reported_at' => now()->toAtomString(),
    ];
    $admin = adminApiAdmin();

    $this->actingAs($admin, 'web')
        ->getJson("/api/v1/admin/agents/{$node->id}")
        ->assertOk()
        ->assertJsonPath('data.capacity', $expected)
        ->assertJsonPath('data.last_seen_at', $expected['reported_at']);

    $this->actingAs($admin, 'web')
        ->getJson('/api/v1/admin/agents')
        ->assertOk()
        ->assertJsonPath('data.0.capacity', $expected);
});

test('a whole-number load average is a number, and an idle host reports zero', function (int|float $load, float $expected): void {
    $node = AgentNode::factory()->create([
        'metadata' => ['resources' => [AgentNode::CPU_TOTAL_METADATA_KEY => 2, AgentNode::CPU_LOAD_1M_METADATA_KEY => $load]],
    ]);

    expect($node->capacity()->cpuLoad1m)->toBe($expected);

    $this->actingAs(adminApiAdmin(), 'web')
        ->getJson("/api/v1/admin/agents/{$node->id}")
        ->assertOk()
        ->assertJsonPath('data.capacity.cpu_total', 2)
        // JSON writes 3.0 as 3; it is still a number, never a string.
        ->assertJsonPath('data.capacity.cpu_load_1m', fn (mixed $value): bool => is_numeric($value) && ! is_string($value) && (float) $value === $expected);
})->with([
    'whole number' => [3, 3.0],
    'zero' => [0, 0.0],
    'fraction' => [1.75, 1.75],
]);

test('values a node did not report, or reported malformed, are null', function (array $metadata): void {
    $node = AgentNode::factory()->create(['metadata' => $metadata, 'last_seen_at' => null]);

    $this->actingAs(adminApiAdmin(), 'web')
        ->getJson("/api/v1/admin/agents/{$node->id}")
        ->assertOk()
        ->assertJsonPath('data.capacity', [
            'memory_total_bytes' => null,
            'memory_available_bytes' => null,
            'active_workloads' => null,
            'maximum_active_workloads' => null,
            'free_workload_slots' => null,
            'cpu_total' => null,
            'cpu_load_1m' => null,
            'disk_total_bytes' => null,
            'disk_available_bytes' => null,
            'disk_minimum_free_bytes' => null,
            'reported_at' => null,
        ]);
})->with([
    'never connected' => [[]],
    'telemetry unavailable' => [[
        'resources' => [
            'cpu_total' => null,
            'cpu_load_1m' => null,
            'memory_total_bytes' => null,
            'memory_available_bytes' => null,
            'disk_total_bytes' => null,
            'disk_available_bytes' => null,
        ],
        'workloads' => ['active' => null],
        'disk_pressure' => ['minimum_workspace_free_bytes' => null],
    ]],
    'malformed' => [[
        'resources' => [
            'cpu_total' => '4',
            'cpu_load_1m' => -1,
            'memory_total_bytes' => -5,
            'memory_available_bytes' => 1.5,
            'disk_total_bytes' => '100',
            'disk_available_bytes' => [],
        ],
        'workloads' => ['active' => 'two', 'maximum_active_workloads' => -1],
        'disk_pressure' => 'normal',
    ]],
]);

test('listing nodes costs the same queries for one node or many', function (): void {
    $admin = adminApiAdmin();
    $metadata = heartbeatPayload()['metadata'];
    AgentNode::factory()->create(['metadata' => $metadata, 'last_seen_at' => now()]);

    $one = adminNodeListQueryCount($admin);

    AgentNode::factory()->count(4)->create(['metadata' => $metadata, 'last_seen_at' => now()]);

    expect(adminNodeListQueryCount($admin))->toBe($one);
});

test('only admins read node capacity', function (): void {
    $node = AgentNode::factory()->create(['metadata' => heartbeatPayload()['metadata']]);
    $user = User::factory()->create();

    $this->actingAs($user, 'web')->getJson('/api/v1/admin/agents')->assertForbidden();
    $this->actingAs($user, 'web')->getJson("/api/v1/admin/agents/{$node->id}")->assertForbidden();
});
