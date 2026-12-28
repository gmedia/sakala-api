<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why a waiting push was let go without deploying it and without telling
 * anyone: it is no longer needed, or somebody chose something else. Recorded
 * as `reason` of the `project.waiting_push_dropped` audit event.
 */
enum WaitingPushDropReason: string
{
    /** A newer push of the project took its place, deployed, or was reported as skipped. */
    case SupersededByPush = 'superseded_by_push';

    /** A deployment of the project already has the commit. */
    case AlreadyDeployed = 'already_deployed';

    /** Someone deployed a chosen commit or rolled back while it waited. */
    case CommitChosen = 'commit_chosen';

    case AutoDeployOff = 'auto_deploy_off';

    /** The project deploys another branch now. */
    case BranchChanged = 'branch_changed';

    case ProjectDeleted = 'project_deleted';
}
