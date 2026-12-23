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
        $policy = new QuotaNoticePolicy;
        $gauge = new QuotaGaugeData($quota, $step[0], $step[1], fillsByDesign: $fillsByDesign);
        $policy->advance($state, $gauge, silent: false);
        $state->exists = true;
        [$inApp, $email] = [$policy->isDueInApp($state, $gauge, $now), $policy->isDueByEmail($state, $gauge, $now)];
        $news[] = implode('+', array_filter([$inApp ? 'app' : null, $email ? 'email' : null])) ?: '-';
        // As the sweep records what it told.
        $state->fill($inApp ? ['app_pending' => false, 'notified_level' => $state->level, 'notified_at' => $now] : []);
        $state->fill($email ? ['email_pending' => false, 'emailed_level' => $state->level, 'emailed_at' => $now] : []);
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

test('a repeat within a week is told late, when it is still there, and not at all when it is not', function (): void {
    expect(quotaNews(WorkspaceQuota::Projects, [[10, 10], [5, 10, 1], [10, 10, 2], [10, 10, 3], [10, 10, 2], [10, 10, 30]]))
        ->toBe(['app+email', '-', '-', '-', 'app+email', '-'])
        ->and(quotaNews(WorkspaceQuota::BucketUsage, [[100, 100], [10, 100, 1], [100, 100, 2], [100, 100, 5]]))
        ->toBe(['app+email', '-', '-', 'app+email'])
        ->and(quotaNews(WorkspaceQuota::Projects, [[10, 10], [5, 10, 1], [10, 10, 2], [5, 10, 2], [5, 10, 10]]))
        ->toBe(['app+email', '-', '-', '-', '-']);
});

test('a waiting notice whose use eased is not told as something less, but once use is back', function (): void {
    expect(quotaNews(WorkspaceQuota::Projects, [[10, 10], [5, 10, 1], [10, 10, 2], [8, 10, 5], [10, 10], [10, 10]]))
        ->toBe(['app+email', '-', '-', '-', 'app+email', '-']);
});

test('a notice in the app about a lowered limit does not hold back the first email', function (): void {
    expect(quotaNews(WorkspaceQuota::Projects, [[10, 20], [10, 10], [5, 10, 1], [10, 10, 1]]))->toBe(['-', 'app', '-', 'email']);
});

test('a small limit is told in the app only, and filling a limit of one is no news', function (): void {
    expect(quotaNews(WorkspaceQuota::Projects, [[2, 3], [3, 3]]))->toBe(['-', 'app'])
        ->and(quotaNews(WorkspaceQuota::CustomDomains, [[1, 1]]))->toBe(['-'])
        ->and(quotaNews(WorkspaceQuota::Projects, [[4, 5]]))->toBe(['app+email']);
});

test('the app hears of a size only what its own sweep does not say', function (WorkspaceQuota $quota, string $reached): void {
    expect(quotaNews($quota, [[80, 100], [100, 100]]))->toBe(['email', $reached]);
})->with([[WorkspaceQuota::DatabaseStorage, 'email'], [WorkspaceQuota::BucketUsage, 'app+email'], [WorkspaceQuota::ValkeyUsage, 'app+email']]);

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

    (new QuotaNoticePolicy)->advance($state, new QuotaGaugeData(WorkspaceQuota::Projects, 10, 10), silent: true);

    expect($state->level)->toBe(QuotaLevel::Reached)
        ->and($state->app_pending)->toBeFalse()
        ->and($state->email_pending)->toBeFalse();
});
