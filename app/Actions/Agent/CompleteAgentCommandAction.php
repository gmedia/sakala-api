<?php

declare(strict_types=1);

namespace App\Actions\Agent;

use App\Actions\Admin\CreateStopProjectCommandAction;
use App\Actions\Deployment\AllocateDeploymentRealtimeSequenceAction;
use App\Actions\Deployment\TransitionDeploymentAction;
use App\Actions\Project\BroadcastRestartOutcomeAction;
use App\Actions\Project\RestartProjectAction;
use App\Data\Agent\DeployProjectResultData;
use App\Data\Agent\ProjectInspectionResultData;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\DeploymentStatus;
use App\Enums\ProjectRestartState;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Enums\ServingMode;
use App\Events\Deployment\DeploymentUpdated;
use App\Exceptions\Agent\CommandConflictException;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Services\Bucket\BucketCommandOutcomeService;
use App\Services\Database\DatabaseCommandOutcomeService;
use App\Services\Project\ProjectInspectionOutcomeService;
use App\Services\Project\SearchHiddenRouteSync;
use App\Services\Runtime\ProjectWorkloadService;
use App\Services\Schedule\ScheduleRunOutcomeService;
use App\Services\Valkey\ValkeyCommandOutcomeService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class CompleteAgentCommandAction
{
    public function __construct(
        private readonly TransitionDeploymentAction $transitionDeployment,
        private readonly CreateStopProjectCommandAction $createStopProjectCommand,
        private readonly ProjectInspectionOutcomeService $inspectionOutcome,
        private readonly AllocateDeploymentRealtimeSequenceAction $allocateRealtimeSequence,
        private readonly ProjectWorkloadService $workloads,
        private readonly DatabaseCommandOutcomeService $databaseOutcome,
        private readonly BucketCommandOutcomeService $bucketOutcome,
        private readonly ValkeyCommandOutcomeService $valkeyOutcome,
        private readonly BroadcastRestartOutcomeAction $broadcastRestartOutcome,
        private readonly ScheduleRunOutcomeService $scheduleRunOutcome,
        private readonly SearchHiddenRouteSync $searchHiddenRoutes,
    ) {}

    /**
     * Mark a claimed/running command as succeeded.
     * Returns true when the transition was performed, false when the command
     * is already in terminal Succeeded state (idempotent repeat).
     *
     * @param  array<string, mixed>|null  $result
     *
     * @throws CommandConflictException when the transition is illegal or the
     *                                  command does not belong to the caller.
     */
    public function handle(AgentNode $agent, string $commandId, ?array $result = null): bool
    {
        DB::transaction(function () use ($agent, $commandId, $result): void {
            $command = AgentCommand::query()
                ->whereKey($commandId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($command->agent_node_id !== $agent->id) {
                throw new CommandConflictException($command);
            }

            if ($command->status->value === AgentCommandStatus::Succeeded->value) {
                return;
            }

            if (! in_array($command->status->value, [
                AgentCommandStatus::Claimed->value,
                AgentCommandStatus::Running->value,
            ], true)) {
                throw new CommandConflictException($command);
            }

            $command->update([
                'status' => AgentCommandStatus::Succeeded,
                'completed_at' => now(),
                'result' => $result,
            ]);

            if ($command->type === AgentCommandType::DeployProject && $command->deployment_id !== null) {
                $this->completeDeployment($agent, $command, DeployProjectResultData::fromArray($result));
            }

            if ($command->type === AgentCommandType::InspectProject && $command->project_id !== null) {
                $this->completeInspection($agent, $command, ProjectInspectionResultData::fromArray($result));
            }

            if ($command->type === AgentCommandType::ReconcileWorkload && $command->project_id !== null) {
                // Drift is reported to operators; nothing is repaired implicitly.
                // Since agent v0.2.0 a restarted log follower runs under the
                // original DeployProject command, which the item names.
                $actionsApplied = is_array($result['actions_applied'] ?? null) ? $result['actions_applied'] : [];
                $followerCommandIds = array_values(array_filter(array_map(
                    static fn (mixed $item): ?string => is_array($item)
                        && ($item['action'] ?? null) === 'restart_log_follower'
                        && is_string($item['command_id'] ?? null)
                        ? $item['command_id']
                        : null,
                    $actionsApplied,
                )));

                AuditEvent::create([
                    'actor_type' => AgentNode::class,
                    'actor_id' => $agent->id,
                    'action' => 'project.reconcile_completed',
                    'subject_type' => Project::class,
                    'subject_id' => $command->project_id,
                    'metadata' => [
                        'command_id' => $command->id,
                        'deployment_id' => $command->deployment_id,
                        'desired_state' => $result['desired_state'] ?? null,
                        'actual_state' => $result['actual_state'] ?? null,
                        'in_sync' => $result['in_sync'] ?? null,
                        'drift_reason' => $result['drift_reason'] ?? null,
                        'actions_applied' => $actionsApplied,
                        'log_follower_command_ids' => $followerCommandIds,
                    ],
                ]);
            }

            if ($command->type->isDatabase()) {
                $this->databaseOutcome->completed($agent, $command);
            }

            if ($command->type->isBucket()) {
                $this->bucketOutcome->completed($agent, $command);
            }

            if ($command->type->isValkey()) {
                $this->valkeyOutcome->completed($agent, $command);
            }

            if ($command->type === AgentCommandType::RunJob) {
                $this->scheduleRunOutcome->completed($command, $result);
            }

            if ($command->type === AgentCommandType::UpdateProjectSearchHidden) {
                $this->searchHiddenRoutes->completed($command, $result);
            }

            if ($command->type->isNodeLevel()) {
                // Result keys only: never echo command payload into the audit trail.
                AuditEvent::create([
                    'actor_type' => AgentNode::class,
                    'actor_id' => $agent->id,
                    'action' => 'agent.command.completed',
                    'subject_type' => AgentCommand::class,
                    'subject_id' => $command->id,
                    'metadata' => [
                        'type' => $command->type->value,
                        'agent_node_id' => $command->agent_node_id,
                        'result_keys' => array_keys($result ?? []),
                        // CleanupRuntime reports counters only; safe to keep.
                        ...($command->type === AgentCommandType::CleanupRuntime ? [
                            'cleaned_workspaces' => $result['cleaned_workspaces'] ?? null,
                            'cleaned_routes' => $result['cleaned_routes'] ?? null,
                            'reclaimed_image_bytes' => $result['reclaimed_image_bytes'] ?? null,
                        ] : []),
                    ],
                ]);
            }

            if ($command->project_id !== null && in_array($command->type, [
                AgentCommandType::RestartProject,
                AgentCommandType::WakeProject,
            ], true)) {
                $this->completeStart($agent, $command);
            }

            if (in_array($command->type, [
                AgentCommandType::StopProject,
                AgentCommandType::SleepProject,
            ], true)) {
                $this->completeStopOrSleep($agent, $command);
            }
        });

        // Reached here only if not already Succeeded (idempotent path returns early)
        return true;
    }

    /**
     * Restart or wake: the workload runs again. A wake also clears `sleeping`
     * and is announced like any other runtime change. A member's restart is
     * audited and always announced with its outcome, also when the project
     * was already running (BroadcastRestartOutcomeAction).
     */
    private function completeStart(AgentNode $agent, AgentCommand $command): void
    {
        // Deployment before project, like TransitionDeploymentAction and the
        // crash reconciliation, so a heartbeat and this cannot deadlock.
        $deployment = $this->lockDeployment($command);
        $project = $this->lockProject($command);

        $previous = $project->runtime_status;
        $applied = $project->status !== ProjectStatus::Suspended && $this->isCurrentWorkload($project, $command);

        $restart = $command->type === AgentCommandType::RestartProject;

        if ($applied) {
            $project->update([
                'runtime_status' => RuntimeStatus::Running,
                ...$this->activation($project, $deployment, $command),
            ]);

            if (! $restart) {
                $this->broadcastRuntimeChange($deployment, $previous, RuntimeStatus::Running);
            }
        }

        if ($restart) {
            AuditEvent::create([
                'actor_type' => AgentNode::class,
                'actor_id' => $agent->id,
                'action' => RestartProjectAction::COMPLETED_AUDIT_ACTION,
                'subject_type' => Project::class,
                'subject_id' => $project->id,
                'metadata' => [
                    'command_id' => $command->id,
                    'deployment_id' => $command->deployment_id,
                    'agent_node_id' => $command->agent_node_id,
                    'outcome' => ProjectRestartState::Succeeded->value,
                    // False for a superseded deployment or a suspended project.
                    'applied' => $applied,
                ],
            ]);

            if ($deployment !== null) {
                $this->broadcastRestartOutcome->handle($deployment, $command, $project->runtime_status, ProjectRestartState::Succeeded);
            }
        }

        if ($command->type === AgentCommandType::WakeProject) {
            AuditEvent::create([
                'actor_type' => AgentNode::class,
                'actor_id' => $agent->id,
                'action' => 'project.wake_completed',
                'subject_type' => Project::class,
                'subject_id' => $project->id,
                'metadata' => [
                    'command_id' => $command->id,
                    'deployment_id' => $command->deployment_id,
                    'agent_node_id' => $command->agent_node_id,
                    'outcome' => 'succeeded',
                    // False for a superseded deployment or a suspended project.
                    'applied' => $applied,
                ],
            ]);
        }
    }

    /**
     * Stop and suspension sleep: nothing serves anymore. An idle sleep keeps
     * the active deployment, because a wake needs its node and a delete has to
     * remove the container the node keeps, and the project reads `sleeping`.
     */
    private function completeStopOrSleep(AgentNode $agent, AgentCommand $command): void
    {
        $deployment = $this->lockDeployment($command);
        $project = $this->lockProject($command);

        $isCurrentWorkload = $this->isCurrentWorkload($project, $command);
        $previous = $project->runtime_status;
        $idleSleep = $command->isIdleSleep();

        if ($idleSleep && $project->status !== ProjectStatus::Suspended) {
            // A deployment that started since owns the status until it ends;
            // a failed or cancelled one falls back to sleeping. A stop that
            // already finished is not undone.
            if ($isCurrentWorkload && in_array($previous, [RuntimeStatus::Running, RuntimeStatus::Crashed], true)) {
                $project->update([
                    'runtime_status' => RuntimeStatus::Sleeping,
                    ...$this->activation($project, $deployment, $command),
                ]);

                $this->broadcastRuntimeChange($deployment, $previous, RuntimeStatus::Sleeping);
            }
        } elseif ($isCurrentWorkload) {
            // Nothing serves anymore; a later crash report or failed
            // redeploy must not read as if a deployment were live.
            $project->update([
                'runtime_status' => RuntimeStatus::Stopped,
                'active_deployment_id' => null,
            ]);

            $this->broadcastRuntimeChange($deployment, $previous, RuntimeStatus::Stopped);
        }

        $action = match (true) {
            $command->isSuspensionStop() => 'project.suspend_completed',
            $command->type === AgentCommandType::StopProject => 'project.stop_completed',
            $idleSleep => 'project.idle_sleep_completed',
            default => 'project.suspend_completed',
        };

        AuditEvent::create([
            'actor_type' => AgentNode::class,
            'actor_id' => $agent->id,
            'action' => $action,
            'subject_type' => Project::class,
            'subject_id' => $project->id,
            'metadata' => [
                'command_id' => $command->id,
                'deployment_id' => $command->deployment_id,
                'agent_node_id' => $command->agent_node_id,
                'outcome' => 'succeeded',
            ],
        ]);
    }

    /**
     * The command's deployment becomes (or stays) the active one; see
     * Project::activationAttributes().
     *
     * @return array{active_deployment_id: string|null, previous_active_deployment_id?: string}
     */
    private function activation(Project $project, ?Deployment $deployment, AgentCommand $command): array
    {
        return $deployment !== null
            ? $project->activationAttributes($deployment)
            : ['active_deployment_id' => $command->deployment_id];
    }

    private function lockDeployment(AgentCommand $command): ?Deployment
    {
        if ($command->deployment_id === null) {
            return null;
        }

        return Deployment::query()
            ->whereKey($command->deployment_id)
            ->lockForUpdate()
            ->first();
    }

    private function lockProject(AgentCommand $command): Project
    {
        // A deleted project still has to record what happened to its workload.
        return Project::withTrashed()
            ->lockForUpdate()
            ->findOrFail($command->project_id);
    }

    /**
     * Same event the crash reconciliation sends, so the console follows a
     * sleep or wake without polling. Nothing is sent when nothing changed.
     */
    private function broadcastRuntimeChange(?Deployment $deployment, RuntimeStatus $previous, RuntimeStatus $next): void
    {
        if ($deployment === null || $previous === $next) {
            return;
        }

        $sequence = $this->allocateRealtimeSequence->handle($deployment);

        DeploymentUpdated::dispatch(
            deploymentId: $deployment->id,
            payload: [
                ...DeploymentUpdated::payloadFor($deployment, $sequence),
                'project_runtime_status' => $next->value,
            ],
        );
    }

    /**
     * Whether the command targets the newest deployment that succeeded. A
     * stale stop or restart of a superseded workload must not change the
     * state of the project.
     */
    private function isCurrentWorkload(Project $project, AgentCommand $command): bool
    {
        if ($command->deployment_id === null) {
            return false;
        }

        return $this->workloads->currentWorkload($project)?->id === $command->deployment_id;
    }

    private function completeInspection(AgentNode $agent, AgentCommand $command, ProjectInspectionResultData $result): void
    {
        $project = $this->inspectionOutcome->recordSuccess($command, $result);

        if ($project === null) {
            // Superseded by a newer inspection; the agent's work is discarded.
            return;
        }

        AuditEvent::create([
            'actor_type' => AgentNode::class,
            'actor_id' => $agent->id,
            'action' => 'project.inspection_completed',
            'subject_type' => Project::class,
            'subject_id' => $project->id,
            'metadata' => [
                'command_id' => $command->id,
                'commit_sha' => $result->commitSha,
                'dockerfile_found' => $result->dockerfileFound,
                'exposed_ports' => $result->exposedPorts,
                'package_manager' => $result->packageManager,
            ],
        ]);
    }

    /**
     * The agent's completion is authoritative for a deployment: record what
     * it applied, mark the deployment succeeded (which flips the project to
     * running), and when the agent could not finish post-commit cleanup,
     * explicitly stop every superseded workload on the same node.
     */
    private function completeDeployment(AgentNode $agent, AgentCommand $command, DeployProjectResultData $result): void
    {
        /** @var Deployment $deployment */
        $deployment = Deployment::query()
            ->whereKey($command->deployment_id)
            ->lockForUpdate()
            ->firstOrFail();

        $deployment->update([
            'applied_resources' => $result->appliedResources?->toArray(),
            'finalization_deferred' => $result->finalizationDeferred,
            'finalization_deferred_reason' => $result->finalizationDeferredReason,
            'serving_mode' => $result->serving ?? ServingMode::Container,
        ]);

        if ($deployment->status->isTerminal()) {
            // Expired or failed by the control plane before the agent reported;
            // keep the record, never resurrect it.
            AuditEvent::create([
                'actor_type' => AgentNode::class,
                'actor_id' => $agent->id,
                'action' => 'deployment.completion_after_terminal',
                'subject_type' => Deployment::class,
                'subject_id' => $deployment->id,
                'metadata' => [
                    'command_id' => $command->id,
                    'status' => $deployment->status->value,
                ],
            ]);

            return;
        }

        // The agent reports phases itself but has no "succeeded" event; the
        // API writes the closing timeline entry so the console sees it.
        $deployment = $this->transitionDeployment->handleWithinTransaction(
            deployment: $deployment,
            nextStatus: DeploymentStatus::Succeeded,
        );

        if (! $result->finalizationDeferred) {
            return;
        }

        $this->stopSupersededDeployments($agent, $command, $deployment, $result);
    }

    private function stopSupersededDeployments(
        AgentNode $agent,
        AgentCommand $command,
        Deployment $deployment,
        DeployProjectResultData $result,
    ): void {
        /** @var Collection<int, Deployment> $superseded */
        $superseded = Deployment::query()
            ->where('project_id', $deployment->project_id)
            ->where('agent_node_id', $deployment->agent_node_id)
            ->where('status', DeploymentStatus::Succeeded)
            ->where('sequence', '<', $deployment->sequence)
            ->whereKeyNot($deployment->id)
            ->orderBy('sequence')
            ->get();

        $stopCommandIds = [];

        foreach ($superseded as $prior) {
            $stop = $this->createStopProjectCommand->handle(
                deployment: $prior,
                reason: 'finalization_deferred:'.($result->finalizationDeferredReason->value ?? 'unknown'),
                idempotencyKey: "deferred-finalization:{$deployment->id}:{$prior->id}",
            );

            $stopCommandIds[] = $stop->id;
        }

        AuditEvent::create([
            'actor_type' => AgentNode::class,
            'actor_id' => $agent->id,
            'action' => 'deployment.finalization_deferred',
            'subject_type' => Deployment::class,
            'subject_id' => $deployment->id,
            'metadata' => [
                'command_id' => $command->id,
                'agent_node_id' => $deployment->agent_node_id,
                'reason' => $result->finalizationDeferredReason?->value,
                'stop_command_ids' => $stopCommandIds,
            ],
        ]);
    }
}
