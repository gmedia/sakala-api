<?php

declare(strict_types=1);

namespace App\Data\Project;

use App\Data\Attachment\AttachedProjectDeployOutcomeData;
use App\Models\Deployment;
use App\Models\Project;

/**
 * One project `projects:serve-static-files` would redeploy, or did: its live
 * deployment, whether that node can start the deployment from the live image
 * without a build, and, after --force, what the redeploy did.
 */
final readonly class StaticFilesCandidateData
{
    public function __construct(
        public Project $project,
        public Deployment $liveDeployment,
        public bool $reusesImage,
        public ?AttachedProjectDeployOutcomeData $outcome = null,
    ) {}

    public function withOutcome(AttachedProjectDeployOutcomeData $outcome): self
    {
        return new self($this->project, $this->liveDeployment, $this->reusesImage, $outcome);
    }
}
