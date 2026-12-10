<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a participant stands on an assignment, worked out when read, never
 * stored (ADR-026, design section 6). "Latest deployment" is the linked
 * project's newest deployment that was not cancelled.
 */
enum AssignmentParticipantStatus: string
{
    /** "Belum mulai": no project linked, or the linked project has no deployment yet. */
    case NotStarted = 'not_started';

    /**
     * "Dipindahkan peserta": the participant moved the linked project to their
     * personal workspace (slice A5), so the link was released. What was
     * submitted before stays; linking another project starts over.
     */
    case Moved = 'moved';

    /** "Berjalan": the latest deployment is queued, building, or starting. */
    case InProgress = 'in_progress';

    /** "Gagal build": the latest deployment failed; `failure_category` says at which step. */
    case Failed = 'failed';

    /** "Belum dicek": the latest deployment succeeded and has no check yet (queued, or the queue is down). */
    case Unchecked = 'unchecked';

    /** "Tidak sehat": the latest deployment succeeded and its latest check failed or could not reach it. */
    case Unhealthy = 'unhealthy';

    /** "Sehat": the latest deployment succeeded and its latest check passed. */
    case Healthy = 'healthy';
}
