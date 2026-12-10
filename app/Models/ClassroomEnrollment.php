<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClassroomEnrollmentSource;
use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomParticipantState;
use App\Services\Learn\ClassroomRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A participant of a class and their class seat, or an invitation from a CSV
 * roster (ADR-026). One active enrollment per account per class, and one
 * invited or active row per invited address per class (partial unique
 * indexes).
 *
 * @property string $id
 * @property string $classroom_id
 * @property int|null $user_id Null for an invitation not yet accepted, and once the account is deleted.
 * @property string|null $seat_workspace_id
 * @property ClassroomEnrollmentStatus $status
 * @property ClassroomEnrollmentSource $source
 * @property string|null $student_number Only when the class asks for one; never in the audit trail.
 * @property string|null $invited_name The name on the CSV row; never in the audit trail.
 * @property string|null $invited_email The lower-cased address on the CSV row; never in the audit trail or the log.
 * @property string|null $invite_token_hash SHA-256 of the token in the invitation email; null once accepted.
 * @property CarbonImmutable|null $invite_expires_at
 * @property CarbonImmutable|null $invited_at When the latest invitation email was sent.
 * @property CarbonImmutable|null $joined_at
 * @property CarbonImmutable|null $removed_at When a teacher removed the participant (status `removed`).
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['classroom_id', 'user_id', 'seat_workspace_id', 'status', 'source', 'student_number', 'invited_name', 'invited_email', 'invite_token_hash', 'invite_expires_at', 'invited_at', 'joined_at', 'removed_at'])]
#[Hidden(['invite_token_hash'])]
class ClassroomEnrollment extends Model
{
    use HasUuids;

    /**
     * The person's active enrollment in the class, with its seat, read fresh
     * on every request like Classroom::staffRoleOf(). Null for staff,
     * invitations, ended rows, and everyone else.
     */
    public static function activeOf(User $user, string $classroomId): ?self
    {
        return self::query()
            ->where('classroom_id', $classroomId)
            ->where('user_id', $user->id)
            ->where('status', ClassroomEnrollmentStatus::Active)
            ->whereNotNull('seat_workspace_id')
            ->first();
    }

    /** The state staff see: an invitation past its expiry is `expired`. */
    public function state(): ClassroomParticipantState
    {
        return match ($this->status) {
            ClassroomEnrollmentStatus::Invited => $this->invite_expires_at?->isFuture() === true
                ? ClassroomParticipantState::Invited
                : ClassroomParticipantState::Expired,
            ClassroomEnrollmentStatus::Active => ClassroomParticipantState::Active,
            ClassroomEnrollmentStatus::Removed => ClassroomParticipantState::Removed,
            ClassroomEnrollmentStatus::Ended => ClassroomParticipantState::Ended,
        };
    }

    /**
     * When classrooms:sweep deletes this participant's seat: for a removed
     * participant ClassroomRules::REMOVED_SEAT_RETENTION_DAYS after removal,
     * or the class's `purge_at` when that comes first; for anyone else the
     * class's `purge_at`, known once the class has ended. Null without a
     * seat, and while the class runs. Needs the `classroom` relation.
     */
    public function seatDeletesAt(): ?CarbonImmutable
    {
        if ($this->seat_workspace_id === null) {
            return null;
        }

        $purgeAt = $this->classroom?->purge_at;

        if ($this->status !== ClassroomEnrollmentStatus::Removed || $this->removed_at === null) {
            return $purgeAt;
        }

        $removedSeatAt = $this->removed_at->addDays(ClassroomRules::REMOVED_SEAT_RETENTION_DAYS);

        return $purgeAt !== null && $purgeAt->lessThan($removedSeatAt) ? $purgeAt : $removedSeatAt;
    }

    /**
     * Rows that take a participant place: active participants and invitations
     * that still work. `max_classroom_participants` counts these.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeHoldingPlace(Builder $query): Builder
    {
        return $query->where(fn (Builder $rows) => $rows
            ->whereIn('status', ClassroomEnrollmentStatus::heldValues())
            ->orWhere(fn (Builder $invited) => $invited
                ->where('status', ClassroomEnrollmentStatus::Invited)
                ->where('invite_expires_at', '>', now())));
    }

    /**
     * Rows in one participant state, for the roster filter.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInState(Builder $query, ClassroomParticipantState $state): Builder
    {
        return match ($state) {
            ClassroomParticipantState::Invited => $query->where('status', ClassroomEnrollmentStatus::Invited)->where('invite_expires_at', '>', now()),
            ClassroomParticipantState::Expired => $query->where('status', ClassroomEnrollmentStatus::Invited)->where('invite_expires_at', '<=', now()),
            ClassroomParticipantState::Active => $query->where('status', ClassroomEnrollmentStatus::Active),
            ClassroomParticipantState::Removed => $query->where('status', ClassroomEnrollmentStatus::Removed),
            ClassroomParticipantState::Ended => $query->where('status', ClassroomEnrollmentStatus::Ended),
        };
    }

    /** @return BelongsTo<Classroom, $this> */
    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The participant's submissions in this class, one per assignment (slice A3).
     *
     * @return HasMany<AssignmentSubmission, $this>
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(AssignmentSubmission::class, 'enrollment_id');
    }

    /** @return BelongsTo<Workspace, $this> */
    public function seatWorkspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'seat_workspace_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ClassroomEnrollmentStatus::class,
            'source' => ClassroomEnrollmentSource::class,
            'invite_expires_at' => 'immutable_datetime',
            'invited_at' => 'immutable_datetime',
            'joined_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
