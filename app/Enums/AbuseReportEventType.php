<?php

declare(strict_types=1);

namespace App\Enums;

/** One step in the timeline of an abuse report. */
enum AbuseReportEventType: string
{
    /** Came in through the public form. */
    case Submitted = 'submitted';

    /** Typed in by an admin. */
    case Recorded = 'recorded';

    /** Found by a detector. */
    case Detected = 'detected';

    /** A detector's finding got worse while its report was open. */
    case Escalated = 'escalated';

    case Triaged = 'triaged';

    case NoteAdded = 'note_added';

    case ProjectSuspended = 'project_suspended';

    case DomainDisabled = 'domain_disabled';

    case BucketLockRequested = 'bucket_lock_requested';

    case ValkeyLockRequested = 'valkey_lock_requested';

    case Resolved = 'resolved';

    case Dismissed = 'dismissed';

    case MarkedDuplicate = 'marked_duplicate';

    case AppealLifted = 'appeal_lifted';

    case AppealUpheld = 'appeal_upheld';

    /** The project was deleted while its appeal was open. */
    case AppealWithdrawn = 'appeal_withdrawn';

    /** The `action` of the audit event written with it. */
    public function auditAction(): string
    {
        return 'abuse_report.'.$this->value;
    }
}
