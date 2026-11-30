<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClassroomEnrollmentSource;
use App\Enums\ClassroomEnrollmentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A participant of a class and their class seat (ADR-026). One active
 * enrollment per account per class (partial unique index).
 *
 * @property string $id
 * @property string $classroom_id
 * @property int|null $user_id Null once the account is deleted.
 * @property string|null $seat_workspace_id
 * @property ClassroomEnrollmentStatus $status
 * @property ClassroomEnrollmentSource $source
 * @property string|null $student_number Only when the class asks for one; never in the audit trail.
 * @property CarbonImmutable|null $joined_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['classroom_id', 'user_id', 'seat_workspace_id', 'status', 'source', 'student_number', 'joined_at'])]
class ClassroomEnrollment extends Model
{
    use HasUuids;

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
            'joined_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
