<?php

declare(strict_types=1);

namespace App\Actions\Agent;

use App\Actions\Deployment\AllocateDeploymentRealtimeSequenceAction;
use App\Data\Agent\AgentReportAcknowledgementData;
use App\Data\Agent\DeploymentLogReportItemData;
use App\Data\Agent\ReportDeploymentLogData;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\LogStream;
use App\Events\Deployment\DeploymentLogCreated;
use App\Exceptions\Agent\CommandConflictException;
use App\Exceptions\Agent\ReportIdempotencyConflictException;
use App\Models\AgentCommand;
use App\Models\AgentNode;
use App\Models\Deployment;
use App\Models\DeploymentLog;
use App\Services\Agent\AgentCommandProgressService;
use App\Services\Agent\AgentCommandReportRecorder;
use App\Services\Agent\AgentReportBoundsService;
use App\Services\Agent\AgentReportIdempotencyService;
use App\Services\Deployment\RuntimeLogBudget;
use App\Services\Deployment\RuntimeLogPolicy;
use App\Services\Security\ProjectSecretValues;
use App\Services\Security\SecretRedactionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReportDeploymentLogAction
{
    public function __construct(
        private readonly AgentReportBoundsService $bounds,
        private readonly AgentReportIdempotencyService $idempotency,
        private readonly SecretRedactionService $redaction,
        private readonly ProjectSecretValues $projectSecrets,
        private readonly AllocateDeploymentRealtimeSequenceAction $allocateRealtimeSequence,
        private readonly AgentCommandProgressService $progress,
        private readonly AgentCommandReportRecorder $commandReports,
        private readonly RuntimeLogBudget $runtimeBudget,
        private readonly RuntimeLogPolicy $runtimePolicy,
    ) {}

    public function handle(
        AgentNode $agent,
        string $commandId,
        ReportDeploymentLogData $data,
    ): AgentReportAcknowledgementData {
        return DB::transaction(function () use ($agent, $commandId, $data): AgentReportAcknowledgementData {
            $command = AgentCommand::query()
                ->whereKey($commandId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertOwnership($agent, $command);

            if ($command->deployment_id === null) {
                // Node-level and inspection commands report against the
                // command itself; there is no deployment timeline to append to.
                return $this->commandReports->recordLogs($command, $data);
            }

            /** @var Deployment $deployment */
            $deployment = Deployment::query()
                ->whereKey($command->deployment_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($command->project_id !== null && $command->project_id !== $deployment->project_id) {
                throw new CommandConflictException($command);
            }

            // Read once per batch; the idempotency hash stays on the raw payload.
            $knownSecrets = $this->projectSecrets->forProject($deployment->project_id);

            $prepared = [];
            $keys = [];
            // With runtime log search on, runtime lines have the project's
            // daily budget instead of the command's (RuntimeLogBudget).
            $dailyRuntimeBudget = RuntimeLogPolicy::enabled();

            foreach ($data->items as $index => $item) {
                $rawPayload = $this->rawPayload($item);
                $key = $this->idempotency->key($data->idempotencyKey, 'log', $index);

                $prepared[] = [
                    'item' => $item,
                    'raw' => $rawPayload,
                    'stored' => $this->storedPayload($rawPayload, $knownSecrets),
                    'key' => $key,
                    'runtime' => RuntimeLogPolicy::isRuntimeLine($command, $item->process, $item->message),
                ];

                if ($key !== null) {
                    $keys[] = $key;
                }
            }

            /** @var array<string, DeploymentLog> $existing */
            $existing = $keys === []
                ? []
                : $command->logs()
                    ->whereIn('idempotency_key', $keys)
                    ->get()
                    ->keyBy('idempotency_key')
                    ->all();

            $duplicateCount = 0;
            $sequences = [];
            $newReports = [];
            $newBytes = 0;
            /** @var array<string, int> $newProcessBytes */
            $newProcessBytes = [];
            /** @var list<int> $runtimeSizes */
            $runtimeSizes = [];

            foreach ($prepared as $report) {
                /** @var DeploymentLogReportItemData $item */
                $item = $report['item'];
                /** @var array<string, mixed> $rawPayload */
                $rawPayload = $report['raw'];
                /** @var array<string, mixed> $storedPayload */
                $storedPayload = $report['stored'];
                /** @var string|null $key */
                $key = $report['key'];
                $runtime = $report['runtime'] === true;
                $payloadHash = $key === null ? null : $this->idempotency->payloadHash($rawPayload);
                $duplicate = $key === null ? null : ($existing[$key] ?? null);

                if ($duplicate !== null) {
                    if ($duplicate->payload_hash !== $payloadHash) {
                        throw new ReportIdempotencyConflictException;
                    }

                    $duplicateCount++;
                    $sequences[] = $duplicate->sequence;

                    continue;
                }

                $newReports[] = [$item, $storedPayload, $key, $payloadHash, $runtime];

                if ($runtime && $dailyRuntimeBudget) {
                    $runtimeSizes[] = strlen($item->message);

                    continue;
                }

                // Each worker's lines (and a job's) have their own budget
                // (ADR-022); the deployment's own lines keep the command's.
                if ($item->process === null) {
                    $newBytes += strlen($item->message);
                } else {
                    $newProcessBytes[$item->process] = ($newProcessBytes[$item->process] ?? 0) + strlen($item->message);
                }
            }

            if ($newReports === []) {
                return $this->acknowledgement($data->items, $duplicateCount, $sequences);
            }

            $this->assertActive($command);

            $bounds = $this->bounds->resolve($command);
            $this->assertWithinBounds($data, $bounds->max_batch_lines, $bounds->max_line_length);

            if ($command->reported_log_bytes + $newBytes > $bounds->max_total_bytes) {
                throw ValidationException::withMessages([
                    'logs' => ['The cumulative log budget for this command has been exceeded.'],
                ]);
            }

            $processBytes = $command->process_log_bytes ?? [];

            foreach ($newProcessBytes as $process => $bytes) {
                if (($processBytes[$process] ?? 0) + $bytes > $bounds->max_total_bytes) {
                    throw ValidationException::withMessages([
                        'logs' => ["The cumulative log budget of process {$process} for this command has been exceeded."],
                    ]);
                }
            }

            $this->progress->markRunning($command);

            $admission = $runtimeSizes === []
                ? null
                : $this->runtimeBudget->admit($deployment->project_id, $runtimeSizes);
            $runtimeIndex = 0;
            $noticeDue = $admission !== null && $admission->noticeDue;

            $nextSequence = (int) $deployment->logs()->max('sequence') + 1;

            foreach ($newReports as [$item, $payload, $key, $payloadHash, $runtime]) {
                /** @var DeploymentLogReportItemData $item */
                /** @var array<string, mixed> $payload */
                /** @var string|null $key */
                /** @var string|null $payloadHash */
                /** @var bool $runtime */
                if ($runtime && $admission !== null && ! $admission->admitted[$runtimeIndex++]) {
                    // Over today's budget: acknowledged, not stored. The
                    // first such line of the day leaves the notice instead.
                    if ($noticeDue) {
                        $this->storeLine($deployment, $command, $nextSequence++, [
                            'stream' => LogStream::System,
                            'message' => $this->runtimePolicy->capNotice(),
                            'recorded_at' => now(),
                            'runtime' => true,
                        ]);
                        $noticeDue = false;
                    }

                    continue;
                }

                $log = $this->storeLine($deployment, $command, $nextSequence, [
                    'stream' => $item->stream,
                    'process' => $item->process,
                    'message' => $payload['message'],
                    'recorded_at' => $item->recordedAt,
                    'idempotency_key' => $key,
                    'payload_hash' => $payloadHash,
                    'runtime' => $runtime,
                ]);

                if ($key !== null) {
                    $existing[$key] = $log;
                }
                $sequences[] = $nextSequence;
                $nextSequence++;
            }

            if ($sequences === []) {
                // Every line was over the budget: acknowledge them at the
                // current end of the log, which the agent only checks for order.
                $sequences[] = $nextSequence - 1;
            }

            if ($newBytes > 0) {
                $command->increment('reported_log_bytes', $newBytes);
            }

            if ($newProcessBytes !== []) {
                foreach ($newProcessBytes as $process => $bytes) {
                    $processBytes[$process] = ($processBytes[$process] ?? 0) + $bytes;
                }

                $command->update(['process_log_bytes' => $processBytes]);
            }

            return $this->acknowledgement($data->items, $duplicateCount, $sequences);
        });
    }

    /**
     * Append one line to the deployment's log and announce it.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function storeLine(Deployment $deployment, AgentCommand $command, int $sequence, array $attributes): DeploymentLog
    {
        $log = $deployment->logs()->create([
            ...$attributes,
            'project_id' => $deployment->project_id,
            'agent_command_id' => $command->id,
            'sequence' => $sequence,
        ]);

        $realtimeSequence = $this->allocateRealtimeSequence->handle($deployment);
        DeploymentLogCreated::dispatch($log, $realtimeSequence);

        return $log;
    }

    /** @return array<string, mixed> */
    private function rawPayload(DeploymentLogReportItemData $item): array
    {
        return [
            'stream' => $item->stream->value,
            'message' => $item->message,
            'recorded_at' => $item->recordedAt->toISOString(),
            // Only when sent, so the hash of a line without it is unchanged.
            ...($item->process === null ? [] : ['process' => $item->process]),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $knownSecrets
     * @return array<string, mixed>
     */
    private function storedPayload(array $payload, array $knownSecrets): array
    {
        return [
            ...$payload,
            'message' => $this->redaction->redactString((string) $payload['message'], $knownSecrets),
        ];
    }

    private function assertOwnership(AgentNode $agent, AgentCommand $command): void
    {
        if ($command->agent_node_id !== $agent->id) {
            throw new CommandConflictException($command);
        }
    }

    /**
     * Logs are accepted while the command runs and, for DeployProject only,
     * after it succeeded: the agent keeps following the container's output
     * (`docker logs --follow`) under the deploy command's identity, also
     * after an agent restart. Failed, cancelled, and expired commands take
     * no further logs. The cumulative byte budget still applies.
     */
    private function assertActive(AgentCommand $command): void
    {
        if (in_array($command->status, [
            AgentCommandStatus::Claimed,
            AgentCommandStatus::Running,
        ], true)) {
            return;
        }

        if ($command->status === AgentCommandStatus::Succeeded
            && $command->type === AgentCommandType::DeployProject) {
            return;
        }

        throw new CommandConflictException($command);
    }

    private function assertWithinBounds(
        ReportDeploymentLogData $data,
        int $maxBatchLines,
        int $maxLineLength,
    ): void {
        if (count($data->items) > $maxBatchLines) {
            throw ValidationException::withMessages([
                'logs' => ['The number of log lines exceeds the command limit.'],
            ]);
        }

        foreach ($data->items as $index => $item) {
            if (strlen($item->message) > $maxLineLength) {
                throw ValidationException::withMessages([
                    "logs.{$index}.message" => ['The message exceeds the command limit.'],
                ]);
            }
        }
    }

    /**
     * @param  list<DeploymentLogReportItemData>  $items
     * @param  list<int>  $sequences
     */
    private function acknowledgement(array $items, int $duplicateCount, array $sequences): AgentReportAcknowledgementData
    {
        if ($sequences === []) {
            throw ValidationException::withMessages([
                'logs' => ['At least one log line is required.'],
            ]);
        }

        return new AgentReportAcknowledgementData(
            acceptedCount: count($items),
            duplicateCount: $duplicateCount,
            firstSequence: min($sequences),
            lastSequence: max($sequences),
        );
    }
}
