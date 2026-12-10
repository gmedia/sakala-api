<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\Models\Classroom;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What AdminClassroomResource shows besides the class row: the host, the
 * staff with their accounts, and the roster, assignment, and snapshot counts.
 * One query per relation or count, however many classes are listed.
 */
final class AdminClassroomDetails
{
    /**
     * @param  Builder<Classroom>  $query
     * @return Builder<Classroom>
     */
    public static function apply(Builder $query): Builder
    {
        return $query
            ->with(self::relations())
            ->withParticipantsCount()
            ->withCount(self::counts());
    }

    public static function load(Classroom $classroom): Classroom
    {
        return $classroom
            ->load(self::relations())
            ->loadRosterCounts()
            ->loadCount(self::counts());
    }

    /** @return array<int|string, mixed> */
    private static function relations(): array
    {
        return [
            'host:id,name,slug',
            'staff' => fn (HasMany $staff) => $staff->orderByRaw("CASE WHEN role = 'teacher' THEN 0 ELSE 1 END")->orderBy('created_at')->orderBy('id'),
            'staff.user',
        ];
    }

    /** @return array<string, mixed> */
    private static function counts(): array
    {
        return [
            // The relation orders by position; a count needs no order.
            'assignments as assignments_count' => fn (Builder $assignments) => $assignments->reorder(),
            'snapshots as snapshots_count' => fn (Builder $snapshots) => $snapshots,
        ];
    }
}
