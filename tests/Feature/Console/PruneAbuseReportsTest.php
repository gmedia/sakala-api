<?php

declare(strict_types=1);

use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportStatus;
use App\Models\AbuseReport;
use App\Models\AbuseReportEvent;
use App\Services\Abuse\AbuseReportJournal;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('closed reports go twelve months after closing, with their timeline, also with the flag off', function (): void {
    config(['sakala.abuse_reports.enabled' => false]);
    $this->freezeSecond();
    $old = AbuseReport::factory()->closed()->create(['resolved_at' => now()->subMonthsNoOverflow(12)->subSecond()]);
    app(AbuseReportJournal::class)->record($old, null, AbuseReportEventType::Submitted);
    $duplicate = AbuseReport::factory()->closed(AbuseReportStatus::Duplicate)->create(['duplicate_of' => $old->id]);
    $kept = AbuseReport::factory()->closed()->create(['resolved_at' => now()->subMonthsNoOverflow(12)]);
    $open = AbuseReport::factory()->create(['created_at' => now()->subYears(3)]);

    $this->artisan('abuse:prune')->expectsOutput('Pruned 1 abuse reports.')->assertSuccessful();

    expect(AbuseReport::query()->pluck('id')->all())->toEqualCanonicalizing([$duplicate->id, $kept->id, $open->id])
        ->and($duplicate->fresh()->duplicate_of)->toBeNull()
        ->and(AbuseReportEvent::query()->exists())->toBeFalse();
});
