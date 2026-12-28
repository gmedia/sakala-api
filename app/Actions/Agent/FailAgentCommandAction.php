<?php

declare(strict_types=1);

namespace App\Actions\Agent;

use App\Actions\Deployment\TransitionDeploymentAction;
use App\Actions\Project\BroadcastRestartOutcomeAction;
use App\Actions\Project\RestartProjectAction;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\AgentNodeDesiredState;
use App\Enums\DeploymentStatus;
use App\Enums\ProjectRestartState;
use App\Exceptions\Agent\CommandConflictException;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Project;
use App\Services\Bucket\BucketCommandOutcomeService;
use App\Services\CustomDomain\CustomDomainRouteSync;
use App\Services\Database\DatabaseCommandOutcomeService;
use App\Services\Deployment\DeploymentFailureClassifier;
use App\Services\Project\ProjectInspectionOutcomeService;
use App\Services\Project\SearchHiddenRouteSync;
use App\Services\Schedule\ScheduleRunOutcomeService;
use App\Services\Security\ProjectSecretValues;
use App\Services\Security\SecretRedactionService;
use App\Services\Valkey\ValkeyCommandOutcomeService;
use Illuminate\Support\Facades\DB;

final class FailAgentCommandAction
{
    public const MAX_ERROR_CODE_LENGTH = 64;

    public const MAX_ERROR_MESSAGE_LENGTH = 1000;

    public const CODE_CANCELLED = 'runtime_cancelled';

    public function __construct(
        private readonly DeploymentFailureClassifier $failureClassifier,
        private readonly TransitionDeploymentAction $transitionDeploymentAction,
        private readonly ProjectInspectionOutcomeService $inspectionOutcome,
        private readonly SecretRedactionService $redaction,
        private readonly ProjectSecretValues $projectSecrets,
        private readonly DatabaseCommandOutcomeService $databaseOutcome,
        private readonly BucketCommandOutcomeService $bucketOutcome,
        private readonly ValkeyCommandOutcomeService $valkeyOutcome,
        private readonly BroadcastRestartOutcomeAction $broadcastRestartOutcome,
        private readonly ScheduleRunOutcomeService $scheduleRunOutcome,
        private readonly CustomDomainRouteSync $customDomainRoutes,
        private readonly SearchHiddenRouteSync $searchHiddenRoutes,
    ) {}

    /**
     * Mark a claimed/running command as failed.
     * Returns true when the transition was performed, false when the command
     * is already in terminal Failed state (idempotent repeat).
     *
     * @throws CommandConflictException when the transition is illegal or the
     *                                  command does not belong to the caller.
     */
    public function handle(
        AgentNode $agent,
        string $commandId,
        string $errorCode,
        string $errorMessage,
    ): bool {
        $errorCode = mb_substr(
            $this->sanitizeCode($errorCode),
            0,
            self::MAX_ERROR_CODE_LENGTH,
        );
        // Redact before bounding (here and for the deployment detail): a cut
        // could hide the shape a secret is recognised by and leave part of it.
        $knownSecrets = $this->projectSecrets->forCommand(AgentCommand::query()->find($commandId));

        $errorMessage = mb_substr(
            $this->redaction->redactString(
                $this->sanitizeMessage($errorMessage),
                $knownSecrets,
            ),
            0,
            self::MAX_ERROR_MESSAGE_LENGTH,
        );

        DB::transaction(function () use ($agent, $commandId, $errorCode, $errorMessage): void {
            $command = AgentCommand::query()
                ->whereKey($commandId)
                ->lockForUpdate()
                ->firstOrFail();

            // Ownership is checked before the idempotent shortcut: a retry
            // is only idempotent for the agent that claimed the command.
            if ($command->agent_node_id !== $agent->id) {
                throw new CommandConflictException($command);
            }

            if ($command->status->value === AgentCommandStatus::Failed->value) {
                return; // idempotent: already failed
            }

            $cancelled = $errorCode === self::CODE_CANCELLED;

            if ($cancelled && $command->status === AgentCommandStatus::Cancelled) {
                return; // idempotent: already cancelled
            }

            if (! in_array($command->status->value, [
                AgentCommandStatus::Claimed->value,
                AgentCommandStatus::Running->value,
            ], true)) {
                throw new CommandConflictException($command);
            }

            $command->update([
                'status' => $cancelled ? AgentCommandStatus::Cancelled : AgentCommandStatus::Failed,
                'failed_at' => $cancelled ? null : now(),
                'error_code' => $errorCode,
                'error_message' => $errorMessage,
            ]);

            if ($command->type === AgentCommandType::DeployProject && $command->deployment_id !== null) {
                $deployment = Deployment::query()
                    ->whereKey($command->deployment_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                // The control plane may already have expired or failed the
                // deployment; a late agent failure must not throw.
                if ($deployment->status->isActive()) {
                    // The owner asked for this cancellation, so it needs no
                    // failure explanation. A cancellation nobody asked for
                    // (the node stopped) keeps the reason on the deployment.
                    $requested = $cancelled && $deployment->cancel_requested_at !== null;

                    $this->transitionDeploymentAction->handleWithinTransaction(
                        deployment: $deployment,
                        nextStatus: $cancelled ? DeploymentStatus::Cancelled : DeploymentStatus::Failed,
                        failureData: $requested ? null : $this->failureClassifier->classify($errorCode),
                        failureDetail: $requested ? null : $errorMessage,
                    );
                }
            }

            if ($command->type === AgentCommandType::InspectProject) {
                // Locks the project before the stale check so a newer
                // inspection can never be overwritten by this late failure.
                $this->inspectionOutcome->recordFailure($command, $errorCode);
            }

            if ($command->type->isDatabase()) {
                $this->databaseOutcome->failed($agent, $command, $errorCode);
            }

            if ($command->type->isBucket()) {
                $this->bucketOutcome->failed($agent, $command, $errorCode);
            }

            if ($command->type->isValkey()) {
                $this->valkeyOutcome->failed($agent, $command, $errorCode);
            }

            if ($command->type === AgentCommandType::RunJob) {
                $this->scheduleRunOutcome->failed($command, $errorCode, $errorMessage);
            }

            if ($command->type === AgentCommandType::UpdateProjectDomains) {
                $this->customDomainRoutes->failed($agent, $command, $errorCode);
            }

            if ($command->type === AgentCommandType::UpdateProjectSearchHidden) {
                $this->searchHiddenRoutes->failed($command, $errorCode);
            }

            if ($command->type === AgentCommandType::ResumeNode) {
                // Preflight failed: the node never became active, so the
                // desired state must not claim otherwise across restarts.
                AgentNode::query()
                    ->whereKey($agent->id)
                    ->where('desired_state', AgentNodeDesiredState::Active)
                    ->update(['desired_state' => AgentNodeDesiredState::Drained]);
            }

            if ($command->type->isNodeLevel()) {
                AuditEvent::create([
                    'actor_type' => AgentNode::class,
                    'actor_id' => $agent->id,
                    'action' => 'agent.command.failed',
                    'subject_type' => AgentCommand::class,
                    'subject_id' => $command->id,
                    'metadata' => [
                        'type' => $command->type->value,
                        'agent_node_id' => $command->agent_node_id,
                        'error_code' => $errorCode,
                        'error_message' => $errorMessage,
                    ],
                ]);
            }

            if (in_array($command->type, [
                AgentCommandType::StopProject,
                AgentCommandType::SleepProject,
            ], true)) {
                // The project keeps its runtime state: a failed idle sleep
                // leaves it running. The sweep asks again later each time,
                // and never again for this deployment when the node said the
                // container is missing (IdleSleepBackoffService).
                $action = match (true) {
                    $command->isSuspensionStop() => 'project.suspend_failed',
                    $command->type === AgentCommandType::StopProject => 'project.stop_failed',
                    $command->isIdleSleep() => 'project.idle_sleep_failed',
                    default => 'project.suspend_failed',
                };

                AuditEvent::create([
                    'actor_type' => AgentNode::class,
                    'actor_id' => $agent->id,
                    'action' => $action,
                    'subject_type' => Project::class,
                    'subject_id' => $command->project_id,
                    'metadata' => [
                        'command_id' => $command->id,
                        'deployment_id' => $command->deployment_id,
                        'error_code' => $errorCode,
                        'error_message' => $errorMessage,
                    ],
                ]);
            }

            if ($command->type === AgentCommandType::RestartProject && $command->project_id !== null) {
                $this->failRestart($agent, $command, $errorCode, $errorMessage);
            }

            if ($command->type === AgentCommandType::WakeProject) {
                // The node kept the sleeping route, so the project stays
                // `sleeping`; the next visit or console request asks again.
                // `runtime_capacity_exceeded` means the node itself was full.
                AuditEvent::create([
                    'actor_type' => AgentNode::class,
                    'actor_id' => $agent->id,
                    'action' => 'project.wake_failed',
                    'subject_type' => Project::class,
                    'subject_id' => $command->project_id,
                    'metadata' => [
                        'command_id' => $command->id,
                        'deployment_id' => $command->deployment_id,
                        'agent_node_id' => $command->agent_node_id,
                        'error_code' => $errorCode,
                        'error_message' => $errorMessage,
                    ],
                ]);
            }
        });

        return true;
    }

    /**
     * A member's restart failed: the project keeps its runtime state (the
     * heartbeat reports what the node runs). Audited like the other lifecycle
     * failures, and announced with its outcome so the Console stops waiting.
     */
    private function failRestart(AgentNode $agent, AgentCommand $command, string $errorCode, string $errorMessage): void
    {
        AuditEvent::create([
            'actor_type' => AgentNode::class,
            'actor_id' => $agent->id,
            'action' => RestartProjectAction::FAILED_AUDIT_ACTION,
            'subject_type' => Project::class,
            'subject_id' => $command->project_id,
            'metadata' => [
                'command_id' => $command->id,
                'deployment_id' => $command->deployment_id,
                'agent_node_id' => $command->agent_node_id,
                'error_code' => $errorCode,
                'error_message' => $errorMessage,
            ],
        ]);

        $deployment = $command->deployment_id === null
            ? null
            : Deployment::query()->whereKey($command->deployment_id)->lockForUpdate()->first();
        $project = Project::withTrashed()->find($command->project_id);

        if ($deployment !== null && $project !== null) {
            $this->broadcastRestartOutcome->handle($deployment, $command, $project->runtime_status, ProjectRestartState::Failed);
        }
    }

    /**
     * Strip only characters that are unsafe in a diagnostic message: C0
     * controls (except tab, LF, CR), DEL, C1 controls, bidi overrides,
     * and zero-width invisibles. Normal printable text — including
     * punctuation such as ':', '/', '=', '-', '.', '(', ')' — is kept
     * verbatim so diagnostic information is not mangled.
     */
    private function sanitizeMessage(string $message): string
    {
        return preg_replace(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x80-\x9F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u',
            '',
            $message,
        ) ?? $message;
    }

    /**
     * Boundary-sanitize a machine-readable error code: keep only a boring
     * token alphabet (letters, digits, dot, underscore, dash) and trim
     * separator characters from the edges. Byte-oriented on purpose, so
     * non-ASCII bytes (including any invalid UTF-8) are dropped without
     * ever failing the pattern.
     */
    private function sanitizeCode(string $code): string
    {
        $code = preg_replace('/[^A-Za-z0-9._-]/', '', $code) ?? $code;

        return trim($code, '._-');
    }
}
