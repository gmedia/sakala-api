<?php

declare(strict_types=1);

namespace App\Actions\Attachment;

use App\Data\Attachment\AttachedProjectDeployOutcomeData;
use App\Data\Deployment\CreateDeploymentData;
use App\Enums\AgentCommandStatus;
use App\Enums\AgentCommandType;
use App\Enums\AttachedRedeploySkipReason;
use App\Enums\NotificationCategory;
use App\Models\AgentCommand;
use App\Models\ManagedBucket;
use App\Models\ManagedDatabase;
use App\Models\ManagedValkey;
use App\Models\Project;
use App\Models\User;
use App\Services\Attachment\AttachedProjectDeployer;
use App\Services\Notification\UserNotifier;
use App\Support\Attachment\CredentialRotation;
use App\Support\Bucket\BucketAudit;
use App\Support\Database\DatabaseAudit;
use App\Support\Valkey\ValkeyAudit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * After a credential rotation that asked for it took effect (a database
 * password, a bucket key, or a Valkey password), redeploys every project attached to that
 * resource that has a live deployment, so its containers get the new
 * credential. Runs from a queued job after the command's transaction, because
 * creating a deployment may ask GitHub. Each project goes through the normal
 * deployment path as whoever asked for the rotation, with every limit; a
 * project that cannot be redeployed is skipped with a reason and keeps
 * `redeploy_required`. The rotation is complete either way.
 *
 * A redeploy runs the commit that is live, not the branch head, so
 * nobody ships unreviewed commits by rotating a password; with nothing
 * build-affecting changed it usually reuses the live image
 * (PlanDeploymentBuildAction). When the live deployment is a rollback (or a
 * redeploy of one), it runs with the same recorded settings. Running again does
 * nothing: the outcome is recorded once, and each deployment has an
 * idempotency key per rotation.
 */
final class RedeployAfterCredentialRotationAction
{
    public function __construct(
        private readonly AttachedProjectDeployer $deployer,
        private readonly UserNotifier $notifier,
    ) {}

    public function handle(string $commandId): void
    {
        $command = AgentCommand::query()->find($commandId);

        if ($command === null
            || ! CredentialRotation::isRotation($command)
            || $command->status !== AgentCommandStatus::Succeeded
            || ! CredentialRotation::redeploysAttached($command)
            || CredentialRotation::redeploysQueued($command)) {
            return;
        }

        $resource = $this->resourceOf($command);
        $requester = CredentialRotation::requester($command);
        $redeploys = [];
        $projects = new Collection;

        if ($resource !== null && $resource->status->isProvisioned()) {
            $projects = $resource->projects()->with(['activeDeployment.settingsSource', 'workspace'])->orderBy('name')->orderBy('projects.id')->get();

            foreach ($projects as $project) {
                $redeploys[] = ['project_id' => $project->id, ...$this->redeploy($command, $project, $requester)];
            }
        }

        $this->record($command, $resource, $redeploys, $projects);
    }

    /**
     * A live project that could not be redeployed still runs with the old
     * credential, which no longer works. The rotation list shows it, but
     * nobody may be looking, so the people who can deploy it are told.
     *
     * @param  list<array{project_id: string, deployment_id: string|null, skipped_reason: string|null}>  $redeploys
     * @param  Collection<int, Project>  $projects
     */
    private function tellSkipped(ManagedDatabase|ManagedBucket|ManagedValkey $resource, array $redeploys, Collection $projects): void
    {
        $byId = $projects->keyBy('id');
        $noun = match (true) {
            $resource instanceof ManagedBucket => 'Secret key bucket',
            $resource instanceof ManagedValkey => 'Password Valkey',
            default => 'Password database',
        };

        foreach ($redeploys as $item) {
            $project = $byId->get($item['project_id']);

            if ($project === null || $item['skipped_reason'] === null || $item['skipped_reason'] === AttachedRedeploySkipReason::NoActiveDeployment->value) {
                continue;
            }

            $this->notifier->sendToProject(
                project: $project,
                category: NotificationCategory::ProjectIssue,
                title: 'Proyek perlu di-deploy ulang',
                message: sprintf(
                    '%s %s sudah diganti, tetapi %s belum bisa di-deploy ulang otomatis (%s). Aplikasi yang berjalan masih memakai nilai lama yang sudah tidak berlaku; deploy ulang proyek ini.',
                    $noun,
                    $resource->name,
                    $project->name,
                    $item['skipped_reason'],
                ),
            );
        }
    }

    /** The database, bucket, or Valkey store whose credential the command rotated, if it still exists. */
    private function resourceOf(AgentCommand $command): ManagedDatabase|ManagedBucket|ManagedValkey|null
    {
        return match ($command->type) {
            AgentCommandType::RotateDatabasePassword => $command->database_id === null ? null : ManagedDatabase::query()->find($command->database_id),
            AgentCommandType::RotateBucketKey => $command->bucket_id === null ? null : ManagedBucket::query()->find($command->bucket_id),
            AgentCommandType::RotateValkeyPassword => $command->valkey_id === null ? null : ManagedValkey::query()->find($command->valkey_id),
            default => null,
        };
    }

    /** @return array{deployment_id: string|null, skipped_reason: string|null} */
    private function redeploy(AgentCommand $command, Project $project, ?User $requester): array
    {
        $active = $project->active_deployment_id === null ? null : $project->activeDeployment;

        if ($active === null) {
            return AttachedProjectDeployOutcomeData::skipped(AttachedRedeploySkipReason::NoActiveDeployment)->toArray();
        }

        // The live commit, unless the project has moved to another branch
        // since; then the branch head, as a manual redeploy would. A live
        // rollback keeps the settings it ran with, so its image is reused
        // instead of rebuilt with the project's newer ones.
        $sameBranch = $active->branch === $project->branch && $active->commit_sha !== null;

        // TODO(api #130, PR C): this runs later as a user read again from the
        // database, with no access token attached, so isAdmin() is true again for an
        // admin and the quota bypass of PilotRuntimeLimitService applies. Harmless
        // until `deploy` is on the token surface; PR C records "requested via token"
        // on the request (docs/AUTHENTICATION.md, "Pekerjaan tertunda") and treats it
        // as a token request here.
        return $this->deployer->deploy($project, $requester, new CreateDeploymentData(
            branch: $project->branch,
            idempotencyKey: CredentialRotation::idempotencyKey($command),
            trigger: CredentialRotation::trigger($command),
            commit_sha: $sameBranch ? $active->commit_sha : null,
            commit_message: $sameBranch ? $active->commit_message : null,
            settingsSource: $sameBranch ? $active->settingsSource : null,
            // Still the chosen commit, so a later monorepo push does not take it as current.
            keepsPinnedCommit: $sameBranch && $active->runsPinnedCommit(),
        ))->toArray();
    }

    /**
     * @param  list<array{project_id: string, deployment_id: string|null, skipped_reason: string|null}>  $redeploys
     * @param  Collection<int, Project>  $projects
     */
    private function record(AgentCommand $command, ManagedDatabase|ManagedBucket|ManagedValkey|null $resource, array $redeploys, Collection $projects): void
    {
        DB::transaction(function () use ($command, $resource, $redeploys, $projects): void {
            /** @var AgentCommand $locked */
            $locked = AgentCommand::query()->whereKey($command->id)->lockForUpdate()->firstOrFail();

            if (CredentialRotation::redeploysQueued($locked)) {
                return;
            }

            $locked->update([
                'request_context' => [
                    ...($locked->request_context ?? []),
                    CredentialRotation::REDEPLOYS_QUEUED_AT_KEY => now()->toAtomString(),
                    CredentialRotation::REDEPLOYS_KEY => $redeploys,
                ],
            ]);

            $metadata = ['command_id' => $locked->id, 'redeploys' => $redeploys];
            $requester = CredentialRotation::requester($locked);

            match (true) {
                $resource instanceof ManagedDatabase => DatabaseAudit::record($requester, DatabaseAudit::PASSWORD_ROTATION_REDEPLOYS_QUEUED, $resource, $metadata),
                $resource instanceof ManagedBucket => BucketAudit::record($requester, BucketAudit::KEY_ROTATION_REDEPLOYS_QUEUED, $resource, $metadata),
                $resource instanceof ManagedValkey => ValkeyAudit::record($requester, ValkeyAudit::PASSWORD_ROTATION_REDEPLOYS_QUEUED, $resource, $metadata),
                default => null,
            };

            if ($resource !== null) {
                $this->tellSkipped($resource, $redeploys, $projects);
            }
        });
    }
}
