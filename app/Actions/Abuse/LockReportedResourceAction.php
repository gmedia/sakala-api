<?php

declare(strict_types=1);

namespace App\Actions\Abuse;

use App\Actions\Bucket\RequestBucketLockAction;
use App\Actions\Valkey\RequestValkeyLockAction;
use App\Enums\AbuseReportEventType;
use App\Exceptions\Abuse\AbuseReasonNamesReporterException;
use App\Exceptions\Abuse\AbuseReportClosedException;
use App\Exceptions\Abuse\AbuseReportMatchChangedException;
use App\Exceptions\Abuse\AbuseReportNotMatchedException;
use App\Exceptions\Abuse\AbuseTargetStateException;
use App\Models\AbuseReport;
use App\Models\AgentCommand;
use App\Models\ManagedBucket;
use App\Models\ManagedValkey;
use App\Models\Project;
use App\Models\User;
use App\Services\Abuse\AbuseReportJournal;
use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Locks a bucket or a Valkey store of the reported project's workspace on
 * its node, as `buckets:lock` and `valkeys:lock` do. Unlocking stays with
 * those commands' counterparts on the server.
 */
final class LockReportedResourceAction
{
    public function __construct(
        private readonly RequestBucketLockAction $lockBucket,
        private readonly RequestValkeyLockAction $lockValkey,
        private readonly AbuseReportJournal $journal,
    ) {}

    /**
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotMatchedException
     * @throws AbuseReportMatchChangedException
     * @throws AbuseReasonNamesReporterException
     * @throws AbuseTargetStateException
     * @throws ValidationException when the bucket is not in the project's workspace
     */
    public function bucket(User $admin, AbuseReport $report, string $bucketId, string $reason): AbuseReport
    {
        $project = $this->project($report);
        $bucket = ManagedBucket::query()->whereKey($bucketId)->where('workspace_id', $project->workspace_id)->first()
            ?? throw ValidationException::withMessages(['bucket_id' => ['Bucket ini bukan milik workspace proyek yang dilaporkan.']]);

        return $this->lock($admin, $report, $project, $bucket, AbuseReportEventType::BucketLockRequested, $reason, ['bucket_id' => $bucket->id],
            fn (): AgentCommand => $this->lockBucket->handle($bucket, lock: true, reason: $reason));
    }

    /**
     * @throws AbuseReportClosedException
     * @throws AbuseReportNotMatchedException
     * @throws AbuseReportMatchChangedException
     * @throws AbuseReasonNamesReporterException
     * @throws AbuseTargetStateException
     * @throws ValidationException when the store is not in the project's workspace
     */
    public function valkey(User $admin, AbuseReport $report, string $valkeyId, string $reason): AbuseReport
    {
        $project = $this->project($report);
        $valkey = ManagedValkey::query()->whereKey($valkeyId)->where('workspace_id', $project->workspace_id)->first()
            ?? throw ValidationException::withMessages(['valkey_id' => ['Valkey ini bukan milik workspace proyek yang dilaporkan.']]);

        return $this->lock($admin, $report, $project, $valkey, AbuseReportEventType::ValkeyLockRequested, $reason, ['valkey_id' => $valkey->id],
            fn (): AgentCommand => $this->lockValkey->handle($valkey, lock: true, reason: $reason));
    }

    /** @throws AbuseReportNotMatchedException */
    private function project(AbuseReport $report): Project
    {
        // Without a workspace there is nothing to lock (`workspace_id IS NULL` would match other rows).
        return $report->project?->workspace_id === null ? throw new AbuseReportNotMatchedException : $report->project;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  Closure(): AgentCommand  $request
     */
    private function lock(User $admin, AbuseReport $report, Project $project, ManagedBucket|ManagedValkey $target, AbuseReportEventType $type, string $reason, array $metadata, Closure $request): AbuseReport
    {
        return DB::transaction(function () use ($admin, $report, $project, $target, $type, $reason, $metadata, $request): AbuseReport {
            try {
                $command = $request();
            } catch (DomainException) {
                throw new AbuseTargetStateException($target->refresh()->status->value);
            }

            $locked = $this->journal->lockOpenAbout($report, $project->id);
            $this->journal->assertDoesNotNameReporter($locked, $reason);
            $this->journal->startTriage($locked, $admin);
            $locked->save();

            $this->journal->record($locked, $admin, $type, $reason, [...$metadata, 'command_id' => $command->id]);

            return $locked;
        });
    }
}
