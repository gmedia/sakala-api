<?php

declare(strict_types=1);

namespace App\Jobs\Abuse;

use App\Enums\AbuseReportCategory;
use App\Notifications\Abuse\AbuseReportReceivedNotification;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Sends the acknowledgement of a report. A mail server that refuses an address
 * usually repeats it in its answer, and an anonymous form must not be able to
 * fill the failed jobs that `platform:health` watches. So a failure is retried
 * and then given up with only the reference in the log, never as a failed job.
 */
final class SendAbuseReportAcknowledgement implements ShouldBeEncrypted, ShouldQueueAfterCommit
{
    use Queueable;

    private const MAX_ATTEMPTS = 3;

    private const RETRY_AFTER_SECONDS = 60;

    /** One more than the job uses itself, so the worker never fails it first. */
    public int $tries = self::MAX_ATTEMPTS + 1;

    public function __construct(
        #[\SensitiveParameter]
        public readonly string $email,
        public readonly string $reference,
        public readonly AbuseReportCategory $category,
    ) {}

    public function handle(): void
    {
        try {
            Notification::route('mail', $this->email)->notifyNow(new AbuseReportReceivedNotification($this->reference, $this->category));
        } catch (Throwable $exception) {
            if ($this->attempts() < self::MAX_ATTEMPTS) {
                $this->release(self::RETRY_AFTER_SECONDS);

                return;
            }

            Log::warning('The acknowledgement of an abuse report could not be sent.', ['reference' => $this->reference, 'exception' => $exception::class]);
        }
    }
}
