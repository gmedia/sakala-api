<?php

declare(strict_types=1);

namespace App\Actions\Project;

use App\Actions\Admin\CreateStopProjectCommandAction;
use App\Actions\Database\DetachDatabaseAction;
use App\Actions\Deployment\CancelDeploymentAction;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\AppealDecision;
use App\Enums\WaitingPushDropReason;
use App\Models\AgentCommand;
use App\Models\AuditEvent;
use App\Models\BucketAttachment;
use App\Models\DatabaseAttachment;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectSchedule;
use App\Models\User;
use App\Models\ValkeyAttachment;
use App\Services\Abuse\SuspensionAppeals;
use App\Services\Deployment\WaitingPushes;
use App\Services\Runtime\ProjectWorkloadService;
use App\Services\Schedule\ScheduleRunCanceller;
use App\Support\Bucket\BucketAudit;
use App\Support\CustomDomain\CustomDomainAudit;
use App\Support\Database\DatabaseAudit;
use App\Support\Valkey\ValkeyAudit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Deleting is a soft delete plus runtime cleanup: a StopProject makes the agent
 * remove the route, the container, and the project's images, and in-flight
 * attempts are cancelled.
 *
 * The project disappears from the API at once, whether or not a node is online.
 * The StopProject has no deadline, so with the node offline the workload keeps
 * serving until that node polls again and receives the command.
 *
 * The data stays until {@see PurgeDeletedProjectsAction} removes it for good.
 */
final class DeleteProjectAction
{
    /** `actor_id` of a deletion without a user. */
    private const SYSTEM_ACTOR_ID = 'project-delete';

    public function __construct(
        private readonly CreateStopProjectCommandAction $createStopCommand,
        private readonly CancelDeploymentAction $cancelDeployment,
        private readonly ProjectWorkloadService $workloads,
        private readonly ScheduleRunCanceller $scheduleRuns,
        private readonly SuspensionAppeals $appeals,
        private readonly WaitingPushes $waitingPushes,
    ) {}

    /**
     * Schedules go with the project (ADR-022): open runs are stopped, then
     * the schedules and their history are deleted, so the dispatcher never
     * sees them again. The StopProject also cancels a job the node runs.
     */
    private function deleteSchedules(Project $project): void
    {
        $project->schedules()->get()->each(function (ProjectSchedule $schedule): void {
            $this->scheduleRuns->cancelOpenRuns($schedule);
            $schedule->delete();
        });
    }

    /**
     * Custom domains go with the project (ADR-024): every claim is soft
     * deleted in the same transaction, under the project row lock, before
     * any claim row is locked. The StopProject removes the node route, and
     * a deleted project has no Edge route. Restoring the project does not
     * bring them back.
     */
    private function deleteDomains(Project $project, ?User $user): void
    {
        foreach ($project->domains()->get() as $domain) {
            $domain->next_check_at = null;
            $domain->save();
            $domain->delete();

            CustomDomainAudit::record($user ?? CustomDomainAudit::PROJECT_DELETE_ACTOR, CustomDomainAudit::DELETED, $domain, [
                'reason' => CustomDomainAudit::DELETE_REASON_PROJECT_DELETED,
            ]);
        }
    }

    private function dropWaitingPush(Project $project): void
    {
        $waiting = $project->waitingPush()->first();

        if ($waiting !== null) {
            $this->waitingPushes->drop($waiting, WaitingPushDropReason::ProjectDeleted);
        }
    }

    /**
     * With $expectedWorkspaceId the project is deleted only while it is still
     * in that workspace, decided under its row lock: emptying a workspace
     * (WorkspaceContentEraser) reads the projects without a lock, and a
     * project a participant moved out of a class seat meanwhile (ADR-026)
     * must not go with the seat. Returns whether it was deleted.
     */
    public function handle(Project $project, ?User $user = null, ?string $expectedWorkspaceId = null): bool
    {
        $deleted = DB::transaction(function () use ($project, $user, $expectedWorkspaceId): bool {
            /** @var Project|null $locked */
            $locked = Project::query()->whereKey($project->id)->lockForUpdate()->first();

            if ($locked === null && $expectedWorkspaceId === null) {
                throw (new ModelNotFoundException)->setModel(Project::class, [$project->id]);
            }

            if ($locked === null || ($expectedWorkspaceId !== null && $locked->workspace_id !== $expectedWorkspaceId)) {
                return false;
            }

            $stopCommandId = $this->stopServingWorkload($locked);
            $this->detachDatabases($locked, $user);
            $this->detachBuckets($locked, $user);
            $this->detachValkeys($locked, $user);
            $this->deleteSchedules($locked);
            $this->deleteDomains($locked, $user);

            $this->dropWaitingPush($locked);

            $locked->delete();
            $this->appeals->closeOpenOf($locked->id, AppealDecision::Withdrawn);

            AuditEvent::create([
                'actor_type' => $user !== null ? User::class : 'system',
                'actor_id' => $user !== null ? (string) $user->id : self::SYSTEM_ACTOR_ID,
                'action' => 'project.deleted',
                'subject_type' => Project::class,
                'subject_id' => $locked->id,
                'metadata' => ['stop_command_id' => $stopCommandId],
            ]);

            return true;
        });

        if (! $deleted) {
            return false;
        }

        // After the delete committed, so no new attempt can start while these
        // are closed. An attempt a node already holds is only asked to stop; if
        // it still succeeds, TransitionDeploymentAction stops what it started.
        Deployment::query()
            ->where('project_id', $project->id)
            ->active()
            ->each(fn (Deployment $deployment) => $this->cancelDeployment->handle($deployment, $user));

        AgentCommand::query()
            ->where('project_id', $project->id)
            ->where('status', AgentCommandStatus::Pending->value)
            ->whereNotIn('type', [AgentCommandType::StopProject->value, AgentCommandType::SleepProject->value])
            ->update([
                'status' => AgentCommandStatus::Cancelled->value,
                'error_code' => 'project_deleted',
                'error_message' => 'The project was deleted before a node claimed this command.',
                'updated_at' => now(),
            ]);

        return true;
    }

    /**
     * A managed database outlives the projects it is attached to (ADR-020):
     * deleting the project only removes the attachment. Under the project row
     * lock, without locking the database, so this cannot deadlock with an
     * attach, which locks the database first.
     */
    private function detachDatabases(Project $project, ?User $user): void
    {
        $attachments = DatabaseAttachment::query()->with('database')->where('project_id', $project->id)->get();

        foreach ($attachments as $attachment) {
            $attachment->delete();

            if ($attachment->database !== null) {
                DatabaseAudit::record($user ?? self::SYSTEM_ACTOR_ID, DatabaseAudit::DETACHED, $attachment->database, [
                    'project_id' => $project->id,
                    'reason' => DetachDatabaseAction::REASON_PROJECT_DELETED,
                ]);
            }
        }
    }

    /**
     * A managed bucket outlives the projects it is attached to (ADR-021),
     * the same way as a database, and under the same lock rule.
     */
    private function detachBuckets(Project $project, ?User $user): void
    {
        $attachments = BucketAttachment::query()->with('bucket')->where('project_id', $project->id)->get();

        foreach ($attachments as $attachment) {
            $attachment->delete();

            if ($attachment->bucket !== null) {
                BucketAudit::record($user ?? self::SYSTEM_ACTOR_ID, BucketAudit::DETACHED, $attachment->bucket, [
                    'project_id' => $project->id,
                    'reason' => BucketAudit::DETACH_REASON_PROJECT_DELETED,
                ]);
            }
        }
    }

    /**
     * A managed Valkey store outlives the projects it is attached to
     * (ADR-023), the same way as a bucket, and under the same lock rule. The
     * StopProject above removes the project's containers from its network.
     */
    private function detachValkeys(Project $project, ?User $user): void
    {
        $attachments = ValkeyAttachment::query()->with('valkey')->where('project_id', $project->id)->get();

        foreach ($attachments as $attachment) {
            $attachment->delete();

            if ($attachment->valkey !== null) {
                ValkeyAudit::record($user ?? self::SYSTEM_ACTOR_ID, ValkeyAudit::DETACHED, $attachment->valkey, [
                    'project_id' => $project->id,
                    'reason' => ValkeyAudit::DETACH_REASON_PROJECT_DELETED,
                ]);
            }
        }
    }

    /**
     * A sleeping or suspended project has no running container, but the node
     * still keeps it, so it gets the same StopProject as a serving one.
     */
    private function stopServingWorkload(Project $project): ?string
    {
        $deployment = $this->workloads->retainedWorkload($project);

        if ($deployment === null) {
            return null;
        }

        return $this->createStopCommand->handle(
            deployment: $deployment,
            reason: 'project_deleted',
            idempotencyKey: "project-delete:{$project->id}:{$deployment->id}",
            removeImages: true,
        )->id;
    }
}
