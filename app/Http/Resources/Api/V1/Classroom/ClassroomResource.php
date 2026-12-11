<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Models\Classroom;
use App\Models\User;
use App\Services\Learn\ClassroomRules;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A class as a member of its host sees it. Staff see the state of the class
 * link; others only the class itself and its participant count.
 *
 * @mixin Classroom
 *
 * @property Classroom $resource
 */
final class ClassroomResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();
        // Lists load the caller's staff row, the host, and the count up front (ClassroomController::index()).
        $role = $this->resource->relationLoaded('staff')
            ? $this->resource->staff->firstWhere('user_id', $user->id)?->role
            : $this->resource->staffRoleOf($user);
        $host = $this->resource->host ?? $this->resource->host()->firstOrFail();

        // Lists count in the query (Classroom::scopeWithParticipantsCount()); a single class counts here.
        if (! array_key_exists('expired_invitations_count', $this->resource->getAttributes())) {
            $this->resource->loadRosterCounts();
        }

        return [
            'id' => $this->resource->id,
            /** The team workspace the class belongs to. */
            'host_workspace_id' => $this->resource->host_workspace_id,
            'name' => $this->resource->name,
            /**
             * `active` (running), `archived` (ended: projects asleep, deploys refused, data kept until `purge_at`), or
             * `purged` (participant data deleted; the class row and its numbers stay).
             */
            'status' => $this->resource->status->value,
            /** When the class ends; an early end moves it to that moment. */
            'ends_at' => $this->resource->ends_at->toAtomString(),
            /**
             * When a Sakala admin ended the class; null otherwise. While set, `PATCH ends_at` answers
             * `409 CLASSROOM_ENDED_BY_ADMIN`: only an admin opens the class again.
             */
            'ended_by_admin_at' => $this->resource->ended_by_admin_at?->toAtomString(),
            /** Days participant data is kept after the class ends (7 to 90). */
            'archive_days' => $this->resource->archive_days,
            /** When the class became `archived`; null while it runs. */
            'archived_at' => $this->resource->archived_at?->toAtomString(),
            /** When seats and participant data are deleted: `ends_at` + `archive_days`, set once the class ends; null before. */
            'purge_at' => $this->resource->purge_at?->toAtomString(),
            /** When participant data was deleted; null until `purged`. */
            'purged_at' => $this->resource->purged_at?->toAtomString(),
            /** Whether joining asks for a student number (NIM). */
            'asks_student_number' => $this->resource->asks_student_number,
            /** Active participants. */
            'participants_count' => (int) $this->resource->participants_count,
            /** Invitations from a CSV roster that are not accepted and not expired. They hold a place each. */
            'invitations_count' => (int) $this->resource->invitations_count,
            /**
             * Invitations from a CSV roster past their expiry, not accepted and not swept yet. They hold no place;
             * the teacher can send them again or revoke them. Decided on read, like the roster's `expired` status.
             */
            'expired_invitations_count' => (int) $this->resource->expired_invitations_count,
            /**
             * Places the class has, from the host's limit profile or the installation default: active participants
             * and live invitations together stay at or below it.
             *
             * @var int
             */
            'max_participants' => app(ClassroomRules::class)->maxParticipantsFor($host),
            /** The caller's role in the class: `teacher`, `mentor`, or null for a host member who is not staff. */
            'role' => $role?->value,
            /**
             * When the current class link expires; null when there is none, it expired, the class has ended, or the
             * caller is not staff. The link itself is only in the response that made it.
             */
            'join_link_expires_at' => $role !== null && $this->resource->acceptsParticipants() && $this->resource->hasActiveJoinLink()
                ? $this->resource->join_expires_at?->toAtomString()
                : null,
            'created_at' => $this->resource->created_at?->toAtomString(),
            'updated_at' => $this->resource->updated_at?->toAtomString(),
        ];
    }
}
