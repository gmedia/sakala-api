<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The notices a participant gets as a class ends (ADR-026, slice A5), each
 * as an in-app notification and an email, sent once per step by
 * classrooms:sweep or by the teacher's action.
 */
enum ClassroomNotice: string
{
    /** ClassroomRules::END_REMINDER_DAYS before `ends_at`: when it ends, when the data goes, how to move projects out. */
    case EndingSoon = 'ending_soon';

    /** At `ends_at`, or when a teacher ends the class early: projects sleep, deploys stop, when the data goes. */
    case Ended = 'ended';

    /** 14 and 3 days before `purge_at`, to participants who still have projects in their seat. */
    case PurgeSoon = 'purge_soon';

    /** A teacher removed the participant: the seat sleeps and is deleted later. */
    case Removed = 'removed';
}
