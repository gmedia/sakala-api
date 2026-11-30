<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Marks the one limit profile the API attaches on its own for a reason
 * (`limit_profiles.automatic_grant`, unique). Admins edit its numbers like
 * any other profile.
 */
enum LimitProfileGrant: string
{
    /** "Kampus terverifikasi": attached to the personal workspace of an account with a verified campus email (ADR-025). */
    case CampusEmail = 'campus_email';
}
