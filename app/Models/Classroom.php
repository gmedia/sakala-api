<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClassroomEnrollmentStatus;
use App\Enums\ClassroomParticipantState;
use App\Enums\ClassroomStaffRole;
use App\Enums\ClassroomStatus;
use App\Models\Concerns\StoresDatesInUtc;
use Carbon\CarbonImmutable;
use Closure;
use Database\Factories\ClassroomFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A class on a team workspace, its host (ADR-026). Staff are in
 * classroom_staff, participants in classroom_enrollments; each participant
 * owns a class seat workspace where the staff are viewers.
 *
 * The class link is found by the SHA-256 hash of its token; the token itself
 * is kept encrypted with APP_KEY so its teacher can copy it again, and is
 * hidden from serialization. Replacing the link overwrites both.
 *
 * @property string $id
 * @property string $host_workspace_id
 * @property string $name
 * @property ClassroomStatus $status
 * @property CarbonImmutable $ends_at
 * @property int $archive_days
 * @property CarbonImmutable|null $purge_at
 * @property bool $asks_student_number
 * @property string|null $join_token_hash
 * @property string|null $join_token_encrypted The class link token, decrypted on read.
 * @property CarbonImmutable|null $join_expires_at
 * @property int|null $created_by
 * @property CarbonImmutable|null $end_reminded_at When classrooms:sweep sent the reminder 7 days before `ends_at`.
 * @property CarbonImmutable|null $archived_at When the class became `archived`.
 * @property CarbonImmutable|null $purge_reminded_14_days_at When the reminder 14 days before `purge_at` went out.
 * @property CarbonImmutable|null $purge_reminded_3_days_at When the reminder 3 days before `purge_at` went out.
 * @property CarbonImmutable|null $purged_at When participant data was removed (status `purged`).
 * @property CarbonImmutable|null $ended_by_admin_at An admin ended the class; its teachers cannot move `ends_at` until an admin opens it again.
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int|null $participants_count Present after withParticipantsCount().
 * @property int|null $invitations_count Live invitations; present after withParticipantsCount().
 * @property int|null $expired_invitations_count Invitations past their expiry, not swept yet; present after withParticipantsCount().
 */
#[Fillable(['host_workspace_id', 'name', 'status', 'ends_at', 'archive_days', 'purge_at', 'asks_student_number', 'join_token_hash', 'join_token_encrypted', 'join_expires_at', 'created_by', 'end_reminded_at', 'archived_at', 'purge_reminded_14_days_at', 'purge_reminded_3_days_at', 'purged_at', 'ended_by_admin_at'])]
#[Hidden(['join_token_hash', 'join_token_encrypted'])]
class Classroom extends Model
{
    /** @use HasFactory<ClassroomFactory> */
    use HasFactory, HasUuids, StoresDatesInUtc;

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The person's role in this class, read fresh like Workspace::roleOf(), so
     * a staff change takes effect on the next request.
     */
    public function staffRoleOf(User $user): ?ClassroomStaffRole
    {
        return ClassroomStaff::query()
            ->where('classroom_id', $this->id)
            ->where('user_id', $user->id)
            ->first(['id', 'role'])
            ?->role;
    }

    /** Running and before `ends_at`: people may still join. */
    public function acceptsParticipants(): bool
    {
        return $this->status === ClassroomStatus::Active && $this->ends_at->isFuture();
    }

    /**
     * The class is over: `archived` or `purged`, or past `ends_at` while the
     * end-of-class sweep has not archived it yet (design section 20, A1 item 6).
     */
    public function hasEnded(): bool
    {
        return ! $this->acceptsParticipants();
    }

    public function hasActiveJoinLink(): bool
    {
        return $this->join_token_hash !== null && $this->join_expires_at?->isFuture() === true;
    }

    /**
     * The roster counts ClassroomResource shows, in one subquery each, so a
     * list of classes costs one query however long it is.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithParticipantsCount(Builder $query): Builder
    {
        return $query->withCount(self::rosterCounts());
    }

    /** The same counts for a class already loaded. */
    public function loadRosterCounts(): self
    {
        return $this->loadCount(self::rosterCounts());
    }

    /**
     * Active participants, live invitations, and expired invitations. Expiry
     * is not stored (design section 20, A2 item 3), so it is decided against
     * now() in the query, like the roster's `status` filter.
     *
     * @return array<string, Closure(Builder<ClassroomEnrollment>): Builder<ClassroomEnrollment>>
     */
    private static function rosterCounts(): array
    {
        // ClassroomEnrollment::scopeInState(), the roster's `status` filter, by name: the relation builder here
        // carries no model type for static analysis.
        $inState = static fn (ClassroomParticipantState $state): Closure => static fn (Builder $enrollments): Builder => $enrollments->scopes(['inState' => [$state]]);

        return [
            'enrollments as participants_count' => static fn (Builder $enrollments): Builder => $enrollments->whereIn('status', ClassroomEnrollmentStatus::heldValues()),
            'enrollments as invitations_count' => $inState(ClassroomParticipantState::Invited),
            'enrollments as expired_invitations_count' => $inState(ClassroomParticipantState::Expired),
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'host_workspace_id');
    }

    /** @return HasMany<ClassroomStaff, $this> */
    public function staff(): HasMany
    {
        return $this->hasMany(ClassroomStaff::class);
    }

    /** @return HasMany<ClassroomEnrollment, $this> */
    public function enrollments(): HasMany
    {
        return $this->hasMany(ClassroomEnrollment::class);
    }

    /**
     * The class's assignments in their order (ADR-026, slice A3).
     *
     * @return HasMany<Assignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class)->orderBy('position')->orderBy('created_at')->orderBy('id');
    }

    /**
     * Deadline snapshots of the class's assignments (ADR-026, slice A6). They
     * stay, with `classroom_id` nulled, when the class is deleted.
     *
     * @return HasMany<AssignmentSnapshot, $this>
     */
    public function snapshots(): HasMany
    {
        return $this->hasMany(AssignmentSnapshot::class);
    }

    /**
     * Invitations from a CSV roster not yet accepted, live or expired. Also
     * the scoped route binding of `{invitation}`, so an accepted row or a row
     * of another class is a 404 there.
     *
     * @return HasMany<ClassroomEnrollment, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(ClassroomEnrollment::class)->where('status', ClassroomEnrollmentStatus::Invited);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ClassroomStatus::class,
            'ends_at' => 'immutable_datetime',
            'archive_days' => 'integer',
            'purge_at' => 'immutable_datetime',
            'asks_student_number' => 'boolean',
            'join_token_encrypted' => 'encrypted',
            'join_expires_at' => 'immutable_datetime',
            'end_reminded_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
            'purge_reminded_14_days_at' => 'immutable_datetime',
            'purge_reminded_3_days_at' => 'immutable_datetime',
            'purged_at' => 'immutable_datetime',
            'ended_by_admin_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
