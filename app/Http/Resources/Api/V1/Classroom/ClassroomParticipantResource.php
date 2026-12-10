<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\OAuthProvider;
use App\Models\ClassroomEnrollment;
use App\Models\OAuthAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of a class roster, for the class's teachers and mentors (ADR-026,
 * design section 7). The name and address come from the CSV row and only
 * exist on rows invited by email; the account is whoever accepted or joined,
 * which may sign in with another address. The account's own address is
 * never shown. Callers set the `classroom` relation: the student number is
 * shown only while the class asks for one.
 *
 * @mixin ClassroomEnrollment
 *
 * @property ClassroomEnrollment $resource
 */
final class ClassroomParticipantResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $enrollment = $this->resource;
        $user = $enrollment->user;
        /** @var OAuthAccount|null $github */
        $github = $user?->oauthAccounts->firstWhere('provider', OAuthProvider::Github);

        return [
            /** The enrollment ID; on an invitation also the `{invitation}` of resend and revoke. */
            'id' => $enrollment->id,
            /**
             * `invited` (invitation email still valid), `expired` (invitation past its expiry, can be sent again),
             * `active` (joined, with a class seat), `removed` (removed by a teacher; the seat sleeps until
             * `seat_deletes_at`), or `ended` (the account was deleted, or the class was purged).
             */
            'status' => $enrollment->state()->value,
            /** `link` (joined through the class link) or `csv` (invited by email from a CSV roster). */
            'source' => $enrollment->source->value,
            /** The name on the CSV row; null for rows that joined through the link, and once ended. */
            'invited_name' => $enrollment->invited_name,
            /** The lower-cased address on the CSV row; null for rows that joined through the link, and once ended. */
            'invited_email' => $enrollment->invited_email,
            /** The student number (NIM); null when the class does not ask for one, or none was given yet. */
            'student_number' => $enrollment->classroom?->asks_student_number === true ? $enrollment->student_number : null,
            /**
             * The account that joined or accepted the invitation, null until then and once ended. It may sign in
             * with an address other than `invited_email`: an invitation forwarded to someone else shows here.
             *
             * @var array{id: int, name: string, username: string, github_username: string|null}|null
             */
            'account' => $user === null ? null : [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'github_username' => $github?->provider_username,
            ],
            /** The participant's class seat workspace, to open their projects as a viewer; null until joined. */
            'seat_workspace_id' => $enrollment->seat_workspace_id,
            /** When the latest invitation email went out; null for rows that joined through the link. */
            'invited_at' => $enrollment->invited_at?->toAtomString(),
            /** When the invitation stops (or stopped) working; null once accepted and for link rows. */
            'invite_expires_at' => $enrollment->status === ClassroomEnrollmentStatus::Invited ? $enrollment->invite_expires_at?->toAtomString() : null,
            /** When the participant joined; null for an invitation. */
            'joined_at' => $enrollment->joined_at?->toAtomString(),
            /** When a teacher removed the participant; null otherwise. */
            'removed_at' => $enrollment->removed_at?->toAtomString(),
            /**
             * When the seat and its projects are deleted: for `removed`, 14 days after `removed_at` or the class's
             * `purge_at` if sooner; for `active`, the class's `purge_at` once the class has ended. Null without a seat
             * and while the class runs.
             */
            'seat_deletes_at' => $enrollment->seatDeletesAt()?->toAtomString(),
        ];
    }
}
