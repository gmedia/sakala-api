<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Data\Abuse\PublicAbuseReportData;
use App\Data\Abuse\PublicAbuseReportResultData;
use App\Enums\AbuseReportEventType;
use App\Enums\AbuseReportFormError;
use App\Enums\AbuseReportSource;
use App\Enums\AbuseReportStatus;
use App\Enums\TurnstileOutcome;
use App\Jobs\Abuse\SendAbuseReportAcknowledgement;
use App\Models\AbuseReport;
use App\Services\Abuse\AbuseReportJournal;
use App\Services\Abuse\AbuseReportRules;
use App\Services\Abuse\ReportedProjectFinder;
use App\Services\Abuse\TurnstileVerifier;
use App\Support\Abuse\AbuseReference;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Keeps a report from the public form. The answer is the same whether or not
 * the address belongs to a project, and the reporter's IP address is stored
 * nowhere. The Turnstile token doubles as the idempotency key: sent twice, it
 * is one report with one reference.
 */
final class SubmitPublicAbuseReportAction
{
    public function __construct(
        private readonly TurnstileVerifier $turnstile,
        private readonly ReportedProjectFinder $projects,
        private readonly AbuseReportJournal $journal,
    ) {}

    public function handle(PublicAbuseReportData $data): PublicAbuseReportResultData
    {
        try {
            return $this->submit($data);
        } catch (QueryException $exception) {
            // Its message has the values of the query, so only the code is logged.
            Log::error('An abuse report could not be stored.', ['sqlstate' => $exception->getCode()]);

            return PublicAbuseReportResultData::refused(AbuseReportFormError::Unavailable);
        }
    }

    private function submit(PublicAbuseReportData $data): PublicAbuseReportResultData
    {
        $submissionKey = hash('sha256', $data->turnstileToken);
        $kept = $this->keptWith($submissionKey);

        if ($kept !== null) {
            return PublicAbuseReportResultData::kept($kept);
        }

        $outcome = $this->turnstile->verify($data->turnstileToken);

        if ($outcome !== TurnstileOutcome::Passed) {
            return PublicAbuseReportResultData::refused(
                $outcome === TurnstileOutcome::Refused ? AbuseReportFormError::Captcha : AbuseReportFormError::Unavailable,
            );
        }

        try {
            $report = $this->store($data, $submissionKey);
        } catch (UniqueConstraintViolationException $exception) {
            // The other half of a double click got there first.
            return PublicAbuseReportResultData::kept($this->keptWith($submissionKey) ?? throw $exception);
        }

        $this->acknowledge($report);

        return PublicAbuseReportResultData::kept($report->reference);
    }

    private function keptWith(string $submissionKey): ?string
    {
        return AbuseReport::query()->where('submission_key', $submissionKey)->first(['id', 'reference'])?->reference;
    }

    private function store(PublicAbuseReportData $data, string $submissionKey): AbuseReport
    {
        $project = $this->projects->find($data->target->host);

        return DB::transaction(function () use ($data, $submissionKey, $project): AbuseReport {
            $now = now();
            $report = AbuseReport::query()->create([
                'reference' => AbuseReference::generate(),
                'source' => AbuseReportSource::PublicForm,
                'category' => $data->category,
                'status' => AbuseReportStatus::New,
                'target_url' => $data->target->url,
                'target_host' => $data->target->host,
                'project_id' => $project?->id,
                'workspace_id' => $project?->workspace_id,
                'reporter_email' => $data->reporterEmail,
                'reporter_name' => $data->reporterName,
                'description' => $data->description,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'submission_key' => $submissionKey,
            ]);

            $this->journal->record($report, null, AbuseReportEventType::Submitted);

            return $report;
        });
    }

    /** Best effort: the report is kept whatever happens here. */
    private function acknowledge(AbuseReport $report): void
    {
        $email = $report->reporter_email;

        if ($email === null || ! config('sakala.email_delivery_enabled')) {
            return;
        }

        // Counted by a keyed hash, so the cache never holds the address.
        $key = 'abuse-report-acknowledgement:'.hash_hmac('sha256', mb_strtolower($email), config()->string('app.key'));

        try {
            RateLimiter::attempt(
                $key,
                AbuseReportRules::ACKNOWLEDGEMENTS_PER_DAY,
                static fn () => SendAbuseReportAcknowledgement::dispatch($email, $report->reference, $report->category),
                CarbonInterface::HOURS_PER_DAY * CarbonInterface::MINUTES_PER_HOUR * CarbonInterface::SECONDS_PER_MINUTE,
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
