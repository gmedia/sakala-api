<?php

declare(strict_types=1);

namespace App\Data\Learn;

use App\Enums\AssignmentParticipantStatus;
use App\Enums\DeploymentFailureCategory;
use App\Models\AssignmentCheck;
use App\Models\AssignmentSubmission;
use App\Models\Deployment;
use App\Models\Project;

/**
 * One participant's progress on one assignment, worked out when read
 * (AssignmentProgress). Nothing here is stored as such.
 */
final readonly class AssignmentProgressData
{
    public function __construct(
        public AssignmentParticipantStatus $status,
        public ?DeploymentFailureCategory $failureCategory = null,
        public ?AssignmentSubmission $submission = null,
        public ?Project $project = null,
        public ?string $checkUrl = null,
        public ?Deployment $latestDeployment = null,
        public ?AssignmentCheck $lastCheck = null,
    ) {}

    public static function notStarted(?AssignmentSubmission $submission = null): self
    {
        return new self(AssignmentParticipantStatus::NotStarted, submission: $submission);
    }

    /** The participant moved the linked project to their personal workspace (slice A5). */
    public static function moved(AssignmentSubmission $submission): self
    {
        return new self(AssignmentParticipantStatus::Moved, submission: $submission);
    }

    public function submitted(): bool
    {
        return $this->submission?->submitted_at !== null;
    }

    /** The commit recorded on "Kumpulkan", or the one its deployment got once checked out. */
    public function submittedCommitSha(): ?string
    {
        if ($this->submission === null) {
            return null;
        }

        return $this->submission->submitted_commit_sha ?? $this->submission->submittedDeployment?->commit_sha;
    }

    /** The commit of the deployment serving the project now. */
    public function runningCommitSha(): ?string
    {
        return $this->project?->activeDeployment?->commit_sha;
    }
}
