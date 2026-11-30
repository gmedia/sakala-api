<?php

declare(strict_types=1);

namespace App\Data\Institution;

/** What one run of `institutions:sweep-verifications` did. */
final class CampusVerificationSweepData
{
    public int $reminded = 0;

    public int $graceStarted = 0;

    public int $expired = 0;

    public int $pendingDeleted = 0;

    public int $codesCleared = 0;
}
