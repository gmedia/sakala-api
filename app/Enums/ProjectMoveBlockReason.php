<?php

declare(strict_types=1);

namespace App\Enums;

/** Why a project cannot leave its class seat right now (`PROJECT_MOVE_BLOCKED`, ADR-026 slice A5). */
enum ProjectMoveBlockReason: string
{
    /** A deployment of the project is queued or running; move it once that ends. */
    case DeploymentInProgress = 'deployment_in_progress';

    /** The attached database, bucket, or Valkey store is also attached to another project of the seat; detach it there first. */
    case ResourceShared = 'resource_shared';

    /** The personal workspace already has a database, bucket, or Valkey store with that name; rename one first. */
    case NameTaken = 'name_taken';
}
