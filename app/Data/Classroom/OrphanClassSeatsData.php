<?php

declare(strict_types=1);

namespace App\Data\Classroom;

/** What one run of `classrooms:delete-orphan-seats` found and did. */
final class OrphanClassSeatsData
{
    /**
     * IDs of the class seats no enrollment points to.
     *
     * @var list<string>
     */
    public array $found = [];

    /** Seats deleted in this run. */
    public int $deleted = 0;

    /** Seats whose projects or resources are still being deleted on their nodes; the next run finishes them. */
    public int $pending = 0;

    /** Seats whose deletion failed (reported); the next run tries again. */
    public int $failed = 0;
}
