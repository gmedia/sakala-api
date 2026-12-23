<?php

declare(strict_types=1);

namespace App\Services\Abuse;

use App\Data\Abuse\DetectorFindingData;
use App\Enums\AbuseDetectorRule;
use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportSeverity;
use App\Enums\AbuseReportStatus;
use App\Enums\ProjectStatus;
use App\Models\AbuseReport;
use App\Models\Project;
use App\Support\Abuse\AbuseReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Turns what a detector finds into one report per ongoing problem. While the
 * report is open, a repeated finding updates it. Once an admin closed it, the
 * same finding stays quiet: for DetectorRules::DECISION_HOLDS_DAYS after a
 * dismissal, and after a resolution until it rests on newer minutes only. A
 * finding worse than the closed one is always reported.
 *
 * Lock order: the project, then its report. The project lock makes two runs
 * take turns; the partial unique index backs it up.
 */
final class DetectorReports
{
    /** Minutes of evidence a report keeps, the newest ones. */
    private const MAX_MINUTES = 60;

    public function __construct(
        private readonly AbuseReportJournal $journal,
    ) {}

    /** The open report the finding is in, or null when it is not reported. */
    public function record(string $projectId, DetectorFindingData $finding): ?AbuseReport
    {
        return DB::transaction(function () use ($projectId, $finding): ?AbuseReport {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->first();

            // Suspended: its last minutes arrive after the decision they led to.
            if ($project === null || $project->status === ProjectStatus::Suspended) {
                return null;
            }

            $open = $this->reports($projectId, $finding->rule)->open()->orderBy('id')->lockForUpdate()->get();
            $same = $open->firstWhere('category', $finding->rule->category());

            if ($same !== null) {
                return $this->update($same, $finding);
            }

            return $open->isNotEmpty() || $this->isSettled($projectId, $finding) ? null : $this->create($project, $finding);
        });
    }

    private function create(Project $project, DetectorFindingData $finding): AbuseReport
    {
        $report = AbuseReport::query()->create([
            'reference' => AbuseReference::generate(),
            'source' => $finding->rule->source(),
            'category' => $finding->rule->category(),
            'status' => AbuseReportStatus::New,
            'severity' => $finding->severity,
            'project_id' => $project->id,
            'workspace_id' => $project->workspace_id,
            'evidence' => $this->evidence($finding, []),
            'first_seen_at' => $finding->startedAt,
            'last_seen_at' => $finding->endedAt,
        ]);

        $this->journal->record($report, null, AbuseReportEventType::Detected, null, $this->found($finding));

        return $report;
    }

    private function update(AbuseReport $report, DetectorFindingData $finding): AbuseReport
    {
        $before = $this->detectedSeverity($report);
        $worse = $finding->severity->isWorseThan($before);

        $report->evidence = $this->evidence($finding, $report->evidence ?? []);
        $report->occurrences++;
        $report->last_seen_at = $finding->endedAt->max($report->last_seen_at);

        // Otherwise the severity stays, which an admin may have set.
        if ($worse && $finding->severity->isWorseThan($report->severity)) {
            $report->severity = $finding->severity;
        }

        if ($worse) {
            // An admin who took the milder finding has not seen this one.
            $this->journal->announceAgain($report);
        }

        $report->save();

        if ($worse) {
            $this->journal->record($report, null, AbuseReportEventType::Escalated, null, $this->found($finding));
        }

        return $report;
    }

    private function isSettled(string $projectId, DetectorFindingData $finding): bool
    {
        $closed = $this->reports($projectId, $finding->rule)
            ->whereNotNull('resolved_at')
            ->orderByDesc('resolved_at')
            ->first();

        if ($closed?->resolved_at === null || $finding->severity->isWorseThan($this->detectedSeverity($closed))) {
            return false;
        }

        return $closed->status === AbuseReportStatus::Actioned
            ? $finding->restsOnFrom->lessThan($closed->resolved_at)
            : $closed->resolved_at->greaterThan(CarbonImmutable::now()->subDays(DetectorRules::DECISION_HOLDS_DAYS));
    }

    /**
     * Reports that already cover the finding. A project that fans out is not
     * reported again as a proxy while a report calls it scanning: both are
     * the same connections.
     *
     * @return Builder<AbuseReport>
     */
    private function reports(string $projectId, AbuseDetectorRule $rule): Builder
    {
        $categories = $rule === AbuseDetectorRule::FanoutSustained
            ? [$rule->category(), AbuseDetectorRule::ScanSuspect->category()]
            : [$rule->category()];

        return AbuseReport::query()->where('project_id', $projectId)->where('source', $rule->source())->whereIn('category', $categories);
    }

    /** What the detector said, whatever an admin made of it since. */
    private function detectedSeverity(AbuseReport $report): ?AbuseReportSeverity
    {
        $severity = $report->evidence['severity'] ?? null;

        return is_string($severity) ? AbuseReportSeverity::tryFrom($severity) : null;
    }

    /** @return array<string, string> */
    private function found(DetectorFindingData $finding): array
    {
        return ['rule' => $finding->rule->value, 'severity' => $finding->severity->value];
    }

    /**
     * The worst finding names the rule; the newest one brings the minutes and
     * the context.
     *
     * @param  array<string, mixed>  $before
     * @return array<string, mixed>
     */
    private function evidence(DetectorFindingData $finding, array $before): array
    {
        $severity = is_string($before['severity'] ?? null) ? AbuseReportSeverity::tryFrom($before['severity']) : null;
        $keepsRule = $severity?->isWorseThan($finding->severity) === true;
        $peak = is_array($before['peak'] ?? null) ? $before['peak'] : [];
        $minutes = [];

        if ($finding->rule->mergesMinutes()) {
            foreach (is_array($before['minutes'] ?? null) ? $before['minutes'] : [] as $minute) {
                $minutes[$minute['ended_at']] = $minute;
            }
        }

        foreach ($finding->minutes as $minute) {
            $minutes[$minute['ended_at']] = $minute;

            foreach ($finding->rule->measures() as $measure) {
                $peak[$measure] = max($peak[$measure] ?? 0, $minute[$measure]);
            }
        }

        ksort($minutes);

        return [
            'rule' => $keepsRule ? $before['rule'] : $finding->rule->value,
            'severity' => $keepsRule ? $before['severity'] : $finding->severity->value,
            'thresholds' => $keepsRule ? $before['thresholds'] : $finding->thresholds,
            'peak' => $peak,
            ...$finding->context,
            'minutes' => array_slice(array_values($minutes), -self::MAX_MINUTES),
        ];
    }
}
