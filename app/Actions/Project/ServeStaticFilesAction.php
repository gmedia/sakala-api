<?php

declare(strict_types=1);

namespace App\Actions\Project;

use App\Data\Deployment\CreateDeploymentData;
use App\Data\Project\StaticFilesCandidateData;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\ProjectStatus;
use App\Enums\RuntimeStatus;
use App\Enums\ServingMode;
use App\Enums\VariableBuildReason;
use App\Models\AgentNode;
use App\Models\Deployment;
use App\Models\Project;
use App\Services\Attachment\AttachedProjectDeployer;
use App\Support\Project\VariableBuildPolicy;
use Illuminate\Database\Eloquent\Builder;

/**
 * Moves live static sites that still run as containers to a node's router
 * (design audit/DESIGN_SEO_SLEEP_2026-12-11.md, part a, "Migrasi"): each is
 * deployed again with its live commit and recorded settings, so a node with
 * AgentNode::IMAGE_REUSE_CAPABILITY starts it from the live image without a
 * build, and, while RuntimeFeatures::staticFilesEnabled(), the node gets
 * `static_files: true` and decides from that image whether it serves files.
 *
 * A candidate is a project that is active and running or asleep, whose live
 * deployment succeeded as a container on a node with
 * AgentNode::STATIC_FILES_CAPABILITY, runs no worker container, and whose
 * project the API predicts is served as files (VariableBuildReason::StaticSite,
 * no release command), with no deployment in progress. The prediction only
 * picks candidates: a site the node does not accept keeps running as a
 * container after its redeploy.
 *
 * Each redeploy goes through the normal deployment path with every limit, for
 * whoever deployed the live version (else the project's creator), triggered as
 * `system`; one that cannot start is skipped with a reason
 * (AttachedProjectDeployer). A live deployment this command created, or one
 * the node already kept as a container (`deployment.static_files.skipped`), is
 * not a candidate again, so repeated runs do not redeploy a site that never
 * qualifies. A redeploy that failed leaves the old version live, and the next
 * run tries it again under a new idempotency key.
 */
final class ServeStaticFilesAction
{
    /**
     * Prefix of the idempotency key of each redeploy, followed by the live
     * deployment's ID and the attempt number, so a redeploy that failed is
     * tried again on the next run instead of being found again.
     */
    public const IDEMPOTENCY_PREFIX = 'serve-static-files:';

    /**
     * Event the node sends when it was asked for files and ran a container
     * (sakala-agent `static-files`), with the reason in `metadata.reason`.
     */
    public const STATIC_FILES_SKIPPED_EVENT = 'deployment.static_files.skipped';

    public function __construct(
        private readonly AttachedProjectDeployer $deployer,
    ) {}

    /**
     * @param  list<string>  $only  Project IDs or slugs; empty means every project.
     * @return list<StaticFilesCandidateData>
     */
    public function candidates(array $only = []): array
    {
        $projects = Project::query()
            ->where('status', ProjectStatus::Active)
            ->whereIn('runtime_status', [RuntimeStatus::Running, RuntimeStatus::Sleeping])
            ->whereNotNull('active_deployment_id')
            ->when($only !== [], fn (Builder $query) => $query->where(fn (Builder $named) => $named
                ->whereIn('slug', $only)
                ->orWhereIn('id', array_values(array_filter($only, static fn (string $value): bool => preg_match('/^[0-9a-f-]{36}$/i', $value) === 1)))))
            ->whereHas('activeDeployment', fn (Builder $deployment) => $deployment
                ->where('status', DeploymentStatus::Succeeded)
                ->where('serving_mode', ServingMode::Container)
                ->where('worker_containers', 0)
                ->whereNotNull('agent_node_id')
                // The node already looked at this image and kept a container,
                // so another redeploy would only do the same again.
                ->whereDoesntHave('events', fn (Builder $events) => $events->where('type', self::STATIC_FILES_SKIPPED_EVENT))
                ->where(fn (Builder $own) => $own
                    ->whereNull('idempotency_key')
                    ->orWhere('idempotency_key', 'not like', self::IDEMPOTENCY_PREFIX.'%')))
            ->whereDoesntHave('deployments', fn (Builder $deployments) => $deployments->active())
            ->with(['activeDeployment.agentNode', 'activeDeployment.requester', 'user'])
            ->orderBy('id')
            ->get();

        $candidates = [];

        foreach ($projects as $project) {
            /** @var Deployment $live */
            $live = $project->activeDeployment;
            $node = $live->agentNode;

            if ($node === null
                || ! $node->hasCapability(AgentNode::STATIC_FILES_CAPABILITY)
                || $project->hasReleaseCommand()
                || VariableBuildPolicy::reasonFor($project) !== VariableBuildReason::StaticSite) {
                continue;
            }

            $candidates[] = new StaticFilesCandidateData(
                project: $project,
                liveDeployment: $live,
                reusesImage: $live->build_fingerprint !== null && $node->hasCapability(AgentNode::IMAGE_REUSE_CAPABILITY),
            );
        }

        return $candidates;
    }

    /**
     * Redeploy each candidate. Called outside any transaction, like every
     * AttachedProjectDeployer caller, because a deployment may ask GitHub.
     *
     * @param  list<StaticFilesCandidateData>  $candidates
     * @return list<StaticFilesCandidateData>
     */
    public function redeploy(array $candidates): array
    {
        return array_map(function (StaticFilesCandidateData $candidate): StaticFilesCandidateData {
            $live = $candidate->liveDeployment;
            // TODO(api #130, PR C): this runs later as a user read again from the
            // database, with no access token attached, so isAdmin() is true again for an
            // admin and the quota bypass of PilotRuntimeLimitService applies. Harmless
            // until `deploy` is on the token surface; PR C records "requested via token"
            // on the request (docs/AUTHENTICATION.md, "Pekerjaan tertunda") and treats it
            // as a token request here.
            $requester = $live->requester ?? $candidate->project->user;
            // Loaded on its own, like any project a deploy starts from: the
            // policy and the deployment read its relations.
            $project = Project::query()->findOrFail($candidate->project->id);

            return $candidate->withOutcome($this->deployer->deploy($project, $requester, new CreateDeploymentData(
                branch: $live->branch,
                idempotencyKey: $this->idempotencyKey($live),
                trigger: DeploymentTrigger::System,
                commit_sha: $live->commit_sha,
                commit_message: $live->commit_message,
                settingsSource: $live,
                keepsPinnedCommit: $live->runsPinnedCommit(),
            )));
        }, $candidates);
    }

    /**
     * `serve-static-files:<live deployment>:<attempt>`: attempts before this
     * one all ended (a candidate has no deployment in progress), so a new
     * number starts a new deployment instead of returning a failed one.
     */
    private function idempotencyKey(Deployment $live): string
    {
        $prefix = self::IDEMPOTENCY_PREFIX.$live->id.':';
        $attempts = Deployment::query()
            ->where('project_id', $live->project_id)
            ->where('idempotency_key', 'like', $prefix.'%')
            ->count();

        return $prefix.($attempts + 1);
    }
}
