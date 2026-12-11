<?php

declare(strict_types=1);

namespace App\Data\Classroom;

/** What one run of `classrooms:delete-orphan-seats` found and did. */
final class OrphanClassSeatsData
{
    /**
     * The class seats no enrollment points to: ID, whether a project or a
     * managed resource is still in it, and the `seat_deletes_at` its owner
     * was told when removed (null when no removal recorded one).
     *
     * @var list<array{id: string, holds_content: bool, deletes_at: string|null}>
     */
    public array $found = [];

    /** Seats deleted in this run. */
    public int $deleted = 0;

    /** Seats that still hold something and whose announced date has not come: left alone unless forced. */
    public int $waiting = 0;

    /** Seats with a database, bucket, or Valkey store a node is still creating (BUSY); the next run tries again. */
    public int $pending = 0;

    /** Seats whose deletion failed (reported); the next run tries again. */
    public int $failed = 0;

    /** Whether SAKALA_CLASSROOM_PURGE_PAUSED kept every seat in place. */
    public bool $purgePaused = false;
}
