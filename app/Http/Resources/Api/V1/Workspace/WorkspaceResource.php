<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Workspace;

use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomStatus;
use App\Models\ClassroomEnrollment;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Runtime\PilotRuntimeLimitService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A workspace as one of its members sees it, with that member's role.
 *
 * @mixin Workspace
 *
 * @property Workspace $resource
 */
final class WorkspaceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $profile = $this->resource->limit_profile_id === null ? null : $this->resource->limitProfile;

        // Callers load these with withSummaryCounts(); a single workspace without them is counted here.
        $attributes = $this->resource->getAttributes();

        if (! array_key_exists('projects_count', $attributes) || ! array_key_exists('active_deployments_count', $attributes)) {
            $this->resource->loadSummaryCounts();
        }

        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'slug' => $this->resource->slug,
            'type' => $this->resource->type->value,
            /**
             * The caller's role here. Owners manage members and the workspace; owners and members manage projects;
             * viewers only read.
             */
            'role' => $this->resource->membership?->role->value,
            /**
             * The limit profile attached by an admin, or null for the default of the workspace type.
             */
            'limit_profile' => $profile === null ? null : ['id' => $profile->id, 'name' => $profile->name],
            /**
             * The region projects and managed databases of this workspace use when they do not name one, from the limit
             * profile, for example `jkt`. Null for any region. One of `GET /api/v1/app/regions` when a node there is
             * available.
             *
             * @var string|null
             */
            'default_region' => app(PilotRuntimeLimitService::class)->defaultRegionOf($this->resource),
            /** Whether this team requires two-factor authentication of its members; an owner sets it. Always false for other types. */
            'requires_two_factor' => $this->resource->two_factor_required_at !== null,
            /**
             * False while the workspace is closed to the caller because they have not turned on two-factor
             * authentication: everything in it answers `403 WORKSPACE_TWO_FACTOR_REQUIRED`, except this resource and
             * `POST leave`. On a class seat it can be false for the class staff, when the team hosting the class
             * requires it. Always true while the installation has two-factor authentication turned off.
             */
            'you_comply' => ! $this->awaitsTwoFactor($request),
            /** Projects in the workspace, not counting deleted ones waiting for purge. */
            'projects_count' => (int) $this->resource->projects_count,
            /**
             * Deployments queued or running in the workspace right now, the number its concurrent deployment limit
             * counts.
             */
            'active_deployments_count' => (int) $this->resource->active_deployments_count,
            /**
             * For a class seat (`type` `class_seat`, ADR-026): the class it belongs to, so its participant and the
             * class staff find the class from the seat. `id` opens `GET app/classrooms/{classroom}/me/assignments` for
             * the participant and the class pages for staff; `status` and `ends_at` are the class's, and writing to an
             * ended class answers `409 CLASSROOM_ARCHIVED`. `purge_at` is when the class's participant data is
             * deleted, null while the class runs. `seat_status` is `active`, or `removed` once a teacher removed the
             * participant (deploys then answer `409 CLASSROOM_PARTICIPANT_REMOVED`). `seat_deletes_at` is when this
             * seat and its projects are deleted unless moved out first (`POST app/projects/{project}/move-to-personal`),
             * null while the seat is not going anywhere. Always present; null for every other type. Only members of
             * the seat (its participant and the class staff as viewers) ever receive this resource.
             */
            'classroom' => $this->classroom(),
            'created_at' => $this->resource->created_at?->toAtomString(),
        ];
    }

    private function awaitsTwoFactor(Request $request): bool
    {
        $attributes = $this->resource->getAttributes();

        // Callers load it with withTwoFactorStateOf(); a single workspace without it is asked here.
        if (array_key_exists(Workspace::AWAITS_TWO_FACTOR_ATTRIBUTE, $attributes)) {
            return (bool) $attributes[Workspace::AWAITS_TWO_FACTOR_ATTRIBUTE];
        }

        $user = $request->user();

        return $user instanceof User && $this->resource->awaitsTwoFactorOf($user);
    }

    /** @return array{id: string, name: string, status: ClassroomStatus, ends_at: string, purge_at: string|null, seat_status: ClassroomEnrollmentStatus, seat_deletes_at: string|null}|null */
    private function classroom(): ?array
    {
        // Lists load it for their class seats up front (Workspace::loadSeatClassrooms()); a single seat loads it here.
        $classroom = $this->resource->isClassSeat() ? $this->resource->seatClassroom : null;

        if ($classroom === null) {
            return null;
        }

        // The enrollment that owns the seat, from the columns seatClassroom() selects with the class.
        $enrollment = (new ClassroomEnrollment)->forceFill([
            'seat_workspace_id' => $this->resource->id,
            'status' => $classroom->getAttribute(Workspace::SEAT_STATUS_ATTRIBUTE),
            'removed_at' => $classroom->getAttribute(Workspace::SEAT_REMOVED_AT_ATTRIBUTE),
        ])->setRelation('classroom', $classroom);

        return [
            'id' => $classroom->id,
            'name' => $classroom->name,
            'status' => $classroom->status,
            'ends_at' => $classroom->ends_at->toAtomString(),
            'purge_at' => $classroom->purge_at?->toAtomString(),
            'seat_status' => $enrollment->status,
            'seat_deletes_at' => $enrollment->seatDeletesAt()?->toAtomString(),
        ];
    }
}
