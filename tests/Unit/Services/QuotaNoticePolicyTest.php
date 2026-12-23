<?php

declare(strict_types=1);

use App\Data\Workspace\QuotaGaugeData;
use App\Enums\QuotaLevel;
use App\Enums\WorkspaceQuota;
use App\Models\WorkspaceQuotaState;
use App\Services\Workspace\QuotaNoticePolicy;
use Carbon\CarbonImmutable;

/**
 * Feeds one quota's use to the policy, an hour apart unless a step says how
 * many days passed, and lists what each step told.
 *
 * @param  list<array{0: int|null, 1: int|null, 2?: int}>  $steps  Used, limit, and days since the step before.
 * @return list<string>
 */
function quotaNews(WorkspaceQuota $quota, array $steps, bool $fillsByDesign = false): array
{
    $state = new WorkspaceQuotaState(['workspace_id' => 'w', 'quota' => $quota]);
    $now = CarbonImmutable::parse('2026-12-23 00:00:00', 'UTC');
    $news = [];

    foreach ($steps as $step) {
        $now = isset($step[2]) ? $now->addDays($step[2]) : $now->addHour();
        $inApp = (new QuotaNoticePolicy)->advance($state, new QuotaGaugeData($quota, $step[0], $step[1], fillsByDesign: $fillsByDesign), $now, silent: false);
        $state->exists = true;
        $news[] = implode('+', array_filter([$inApp ? 'app' : null, $state->email_pending ? 'email' : null])) ?: '-';
        $state->email_pending = false;
    }

    return $news;
}

test('each level is told once per crossing', function (): void {
    expect(quotaNews(WorkspaceQuota::Projects, [[7, 10], [8, 10], [9, 10], [10, 10], [10, 10], [9, 10], [10, 10]]))
        ->toBe(['-', 'app+email', '-', 'app+email', '-', '-', '-']);
});

test('use that hovers around the threshold is one crossing until it falls below 70 %', function (): void {
    expect(quotaNews(WorkspaceQuota::Projects, [[80, 100], [79, 100], [80, 100], [70, 100, 8], [80, 100], [69, 100], [80, 100]]))
        ->toBe(['app+email', '-', '-', '-', '-', '-', 'app+email']);
});

test('a new crossing within a week is not told again, a worse one is', function (): void {
    expect(quotaNews(WorkspaceQuota::ActiveContainers, [[8, 10], [0, 10], [8, 10], [0, 10], [10, 10], [0, 10], [10, 10, 6], [0, 10], [10, 10, 2]]))
        ->toBe(['app+email', '-', '-', '-', 'app+email', '-', '-', '-', 'app+email']);
});

test('a small limit is told in the app only, and filling a limit of one is no news', function (): void {
    expect(quotaNews(WorkspaceQuota::Projects, [[2, 3], [3, 3]]))->toBe(['-', 'app'])
        ->and(quotaNews(WorkspaceQuota::CustomDomains, [[1, 1]]))->toBe(['-'])
        ->and(quotaNews(WorkspaceQuota::Projects, [[4, 5]]))->toBe(['app+email']);
});

test('sizes are only emailed: their own sweeps already tell the app', function (WorkspaceQuota $quota): void {
    expect(quotaNews($quota, [[80, 100], [100, 100]]))->toBe(['email', 'email']);
})->with([WorkspaceQuota::DatabaseStorage, WorkspaceQuota::BucketUsage, WorkspaceQuota::ValkeyUsage]);

test('deployments, builds, allocations, and a cache store that fills by design are never told', function (): void {
    foreach ([WorkspaceQuota::ActiveDeployments, WorkspaceQuota::BuildsPerHour, WorkspaceQuota::BucketAllocation, WorkspaceQuota::ValkeyAllocation] as $quota) {
        expect(quotaNews($quota, [[100, 100]]))->toBe(['-']);
    }

    expect(quotaNews(WorkspaceQuota::ValkeyUsage, [[100, 100]], fillsByDesign: true))->toBe(['-']);
});

test('a lowered limit is told in the app without an email, and later growth is emailed', function (): void {
    expect(quotaNews(WorkspaceQuota::Projects, [[8, 20], [8, 10], [10, 10]]))->toBe(['-', 'app', 'app+email'])
        // Lowered and grown over it at once: the use alone would not have been there.
        ->and(quotaNews(WorkspaceQuota::Projects, [[2, 20], [9, 10]]))->toBe(['-', 'app+email'])
        ->and(quotaNews(WorkspaceQuota::DatabaseStorage, [[50, 100], [50, 0]]))->toBe(['-', '-']);
});

test('a raised limit starts over', function (): void {
    expect(quotaNews(WorkspaceQuota::Projects, [[10, 10], [10, 12], [12, 12]]))->toBe(['app+email', '-', 'app+email'])
        ->and(quotaNews(WorkspaceQuota::Projects, [[10, 10], [10, null], [500, null]]))->toBe(['app+email', '-', '-']);
});

test('an unknown size changes nothing', function (): void {
    expect(quotaNews(WorkspaceQuota::BucketUsage, [[80, 100], [null, 100], [81, 100]]))->toBe(['email', '-', '-']);
});

test('a silent look records without telling', function (): void {
    $state = new WorkspaceQuotaState(['workspace_id' => 'w', 'quota' => WorkspaceQuota::Projects]);

    expect((new QuotaNoticePolicy)->advance($state, new QuotaGaugeData(WorkspaceQuota::Projects, 10, 10), CarbonImmutable::now(), silent: true))->toBeFalse()
        ->and($state->level)->toBe(QuotaLevel::Reached)
        ->and($state->email_pending)->toBeFalse()
        ->and($state->notified_at)->toBeNull();
});
