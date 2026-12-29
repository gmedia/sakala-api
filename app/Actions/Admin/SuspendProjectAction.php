<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Actions\Valkey\ValkeySuspensionLock;
use App\Data\Admin\ProjectControlData;
use App\Data\Admin\ProjectControlResultData;
use App\Enums\AgentCommandType;
use App\Enums\DeploymentStatus;
use App\Enums\NotificationCategory;
use App\Enums\ProjectControlAction;
use App\Enums\ProjectStatus;
use App\Enums\UsageSignalType;
use App\Models\AgentCommand;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ProjectControlRequest;
use App\Models\ProjectSchedule;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\Project\ProjectSuspendedNotification;
use App\Services\Abuse\DetectorRules;
use App\Services\Database\DatabaseExportBlock;
use App\Services\Notification\UserNotifier;
use App\Services\Schedule\ScheduleRunCanceller;
use App\Support\Abuse\SuspensionContact;
use App\Support\Database\RowLock;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class SuspendProjectAction
{
    public function __construct(
        private readonly CreateSuspensionCommandAction $createSuspensionCommand,
        private readonly ScheduleRunCanceller $scheduleRuns,
        private readonly RecordUsageSignalAction $recordAction,
        private readonly UserNotifier $notifier,
        private readonly ValkeySuspensionLock $valkeyLocks,
        private readonly DatabaseExportBlock $databaseExports,
    ) {}

    private function findExistingRequest(
        ProjectControlData $data,
    ): ?ProjectControlRequest {
        if ($data->idempotencyKey === null) {
            return null;
        }

        return ProjectControlRequest::query()
            ->where('idempotency_key', $data->idempotencyKey)
            ->first();
    }

    private function findExistingCommand(
        ProjectControlData $data,
    ): ?AgentCommand {
        if ($data->idempotencyKey === null) {
            return null;
        }

        return AgentCommand::query()
            ->where('idempotency_key', $data->idempotencyKey)
            ->first();
    }

    private function assertIdempotentRetry(
        ProjectControlRequest $request,
        Project $project,
        ?User $user,
        ProjectControlAction $action,
        ProjectControlData $data,
    ): void {
        if (
            $request->project_id !== $project->id
            || $request->action !== $action
            || $request->reason !== $data->reason
            || $request->actor_type !== ($user === null ? AuditEvent::SYSTEM_ACTOR_TYPE : User::class)
            || (string) $request->actor_id !== (string) $user?->id
        ) {
            abort(
                409,
                'Idempotency key ini sudah dipakai untuk permintaan lain. Pakai key baru.',
            );
        }
    }

    /**
     * An idle sleep that is still open does not count: it only stops what the
     * suspension stops anyway, and must not keep an admin waiting. A static
     * site's suspension is a StopProject (CreateSuspensionCommandAction).
     */
    private function findPendingSuspendCommand(
        Project $project,
    ): ?AgentCommand {
        return AgentCommand::query()
            ->where('project_id', $project->id)
            ->whereIn('type', [AgentCommandType::SleepProject, AgentCommandType::StopProject])
            ->open()
            ->latest('created_at')
            ->get()
            ->first(static fn (AgentCommand $command): bool => $command->carriesOutSuspension());
    }

    /**
     * Without a user the platform suspends by itself: the request and the
     * audit event name the system, without an address, and the notices say so.
     *
     * With $recorded, the caller writes what belongs to a new suspension in
     * its transaction, under the project row lock (an abuse report's timeline);
     * throwing there undoes the suspension. Not called for a retried request,
     * which was recorded the first time.
     *
     * @param  (Closure(ProjectControlRequest): void)|null  $recorded
     */
    public function handle(
        Project $project,
        ?User $user,
        ProjectControlData $data,
        ?Closure $recorded = null,
    ): ProjectControlResultData {
        $result = $this->apply($project, $user, $data, $recorded);

        // After commit, in its own transaction (ValkeySuspensionLock). The
        // suspension stands whatever happens here; a failure is reported.
        try {
            $this->valkeyLocks->suspended($result->project);
        } catch (Throwable $exception) {
            report($exception);
        }

        return $result;
    }

    /** @param  (Closure(ProjectControlRequest): void)|null  $recorded */
    private function apply(
        Project $project,
        ?User $user,
        ProjectControlData $data,
        ?Closure $recorded,
    ): ProjectControlResultData {
        return DB::transaction(function () use (
            $project,
            $user,
            $data,
            $recorded,
        ): ProjectControlResultData {
            // The workspace before the project, as every path that takes both
            // (ContainerSlotLock): its database exports close with this.
            Workspace::query()->whereKey($project->workspace_id)->lock(RowLock::NO_KEY_UPDATE)->first(['id']);

            /** @var Project $lockedProject */
            $lockedProject = Project::query()
                ->lockForUpdate()
                ->findOrFail($project->id);

            $existingRequest = $this->findExistingRequest($data);

            if ($existingRequest !== null) {
                $this->assertIdempotentRetry(
                    request: $existingRequest,
                    project: $lockedProject,
                    user: $user,
                    action: ProjectControlAction::Suspend,
                    data: $data,
                );

                /** @var array<string, mixed> $responseContext */
                $responseContext = $existingRequest->response_context ?? [];

                return new ProjectControlResultData(
                    project: $lockedProject->refresh(),
                    command: $existingRequest->agentCommand,
                    responseContext: $responseContext,
                );
            }

            $existingCommand = $this->findExistingCommand($data);

            if ($existingCommand !== null) {
                abort(409, 'Idempotency key ini sudah dipakai untuk permintaan lain. Pakai key baru.');
            }

            if ($lockedProject->status === ProjectStatus::Suspended) {
                abort(409, 'Proyek ini sudah ditangguhkan.');
            }

            $pendingSuspendCommand = $this->findPendingSuspendCommand(
                $lockedProject,
            );

            if ($pendingSuspendCommand !== null) {
                abort(409, 'Command penangguhan proyek ini masih berjalan. Tunggu sampai selesai.');
            }

            $deployment = Deployment::query()
                ->where('project_id', $lockedProject->id)
                ->where('status', DeploymentStatus::Succeeded)
                ->whereNotNull('agent_node_id')
                ->orderByDesc('sequence')
                ->first();

            $lockedProject->update([
                'status' => ProjectStatus::Suspended,
            ]);
            $this->databaseExports->close($lockedProject->workspace_id);

            // A suspension sleeps the project, and a sleep leaves running jobs
            // alone (ADR-022), so its open schedule runs are stopped here.
            $lockedProject->schedules()->get()->each(fn (ProjectSchedule $schedule) => $this->scheduleRuns->cancelOpenRuns($schedule));

            $responseContext = [
                'project_status' => $lockedProject->status->value,
                'runtime_status' => $lockedProject->runtime_status->value,
            ];

            $idempotencyKey = $data->idempotencyKey ?? Str::uuid()->toString();

            $controlRequest = ProjectControlRequest::create([
                'project_id' => $lockedProject->id,
                'action' => ProjectControlAction::Suspend,
                'idempotency_key' => $idempotencyKey,
                'actor_type' => $user === null ? AuditEvent::SYSTEM_ACTOR_TYPE : User::class,
                'actor_id' => $user?->id,
                'reason' => $data->reason,
                'response_context' => $responseContext,
            ]);

            $command = null;

            if ($deployment !== null) {
                $command = $this->createSuspensionCommand->handle(
                    deployment: $deployment,
                    user: $user,
                    reason: $data->reason,
                    idempotencyKey: $idempotencyKey,
                    responseContext: $responseContext,
                );

                $controlRequest->update([
                    'agent_command_id' => $command->id,
                ]);
            }

            AuditEvent::create([
                'actor_type' => $user === null ? AuditEvent::SYSTEM_ACTOR_TYPE : User::class,
                'actor_id' => $user === null ? DetectorRules::EGRESS_ACTOR_ID : $user->id,
                'action' => 'project.suspend_requested',
                'subject_type' => Project::class,
                'subject_id' => $lockedProject->id,
                // Without a user, the request is the heartbeat of a node.
                'ip_address' => $user === null ? null : request()->ip(),
                'user_agent' => $user === null ? null : request()->userAgent(),
                'metadata' => [
                    'reason' => $data->reason,
                    'command_id' => $command?->id,
                    'deployment_id' => $deployment?->id,
                    'agent_node_id' => $deployment?->agent_node_id,
                ],
            ]);

            if ($user !== null) {
                $this->recordAction->handle(
                    type: UsageSignalType::ManualIntervention,
                    count: 1,
                    scope: 'project',
                    scopeId: (string) $lockedProject->id,
                    tags: ['action_code' => 'manual_suspend'],
                );
            }

            $this->notifyOwner($lockedProject, $data->reason, automatic: $user === null);

            if ($recorded !== null) {
                $recorded($controlRequest);
            }

            return new ProjectControlResultData(
                project: $lockedProject->refresh(),
                command: $command,
                responseContext: $responseContext,
            );
        });
    }

    /**
     * Only on a new suspension, so a retried request tells nobody twice. The
     * reason reaches everyone who can act on the project (in a personal
     * workspace, the owner) as the admin wrote it, so it must not name whoever
     * reported the project. The notice ignores notification preferences.
     */
    private function notifyOwner(Project $project, string $reason, bool $automatic): void
    {
        $by = $automatic ? 'otomatis oleh Sakala' : 'oleh admin Sakala';
        // An automatic reason names the appeal itself (SuspendScanningProjectAction::REASON).
        $contact = $automatic ? '' : ' Kalau menurutmu keputusan ini keliru, '.SuspensionContact::inApp().'.';

        $this->notifier->sendToProject(
            $project,
            NotificationCategory::ProjectIssue,
            'Proyek ditangguhkan',
            "{$project->name} ditangguhkan {$by}, jadi trafiknya diputus dan belum bisa di-deploy. Alasannya: {$reason}{$contact}",
            mandatory: true,
        );

        if (! config('sakala.email_delivery_enabled')) {
            return;
        }

        // Who to tell is read after the commit too, so it can never fail the suspension.
        DB::afterCommit(function () use ($project, $reason, $automatic): void {
            try {
                $recipients = $this->notifier->projectRecipients($project);
            } catch (Throwable $exception) {
                report($exception);

                return;
            }

            foreach ($recipients as $recipient) {
                try {
                    $recipient->notify(new ProjectSuspendedNotification($project->id, $project->name, $reason, $automatic));
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }
}
