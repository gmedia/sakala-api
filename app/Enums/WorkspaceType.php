<?php

declare(strict_types=1);

namespace App\Enums;

enum WorkspaceType: string
{
    /** Created with every account; one per user, cannot be renamed, shared, or left. */
    case Personal = 'personal';

    case Team = 'team';

    /**
     * A class seat (ADR-026): made when a participant joins a class, owned by
     * that participant, with the class staff as viewers. Its members change
     * only through the class, never through the workspace endpoints.
     */
    case ClassSeat = 'class_seat';
}
