<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClassroomStaffRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A teacher or mentor of a class (ADR-026). Every staff member is a `viewer`
 * in each class seat of the class.
 *
 * @property string $id
 * @property string $classroom_id
 * @property int $user_id
 * @property ClassroomStaffRole $role
 * @property CarbonImmutable|null $teacher_since When the row last became a teacher; null for a mentor. Set on save.
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['classroom_id', 'user_id', 'role', 'teacher_since'])]
class ClassroomStaff extends Model
{
    use HasUuids;

    protected $table = 'classroom_staff';

    /**
     * Keeps `teacher_since` in step with `role` on every Eloquent save, which
     * is how every path writes staff: set when the row becomes a teacher,
     * cleared when it becomes a mentor. The end-of-class survey reads it.
     */
    protected static function booted(): void
    {
        static::saving(function (self $staff): void {
            if ($staff->role !== ClassroomStaffRole::Teacher) {
                $staff->teacher_since = null;
            } elseif ($staff->teacher_since === null || $staff->isDirty('role')) {
                $staff->teacher_since = CarbonImmutable::now();
            }
        });
    }

    /** Whether this row was a teacher at or before $moment. */
    public function wasTeacherAt(CarbonImmutable $moment): bool
    {
        return $this->role === ClassroomStaffRole::Teacher
            && $this->teacher_since !== null
            && $this->teacher_since->lessThanOrEqualTo($moment);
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

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'role' => ClassroomStaffRole::class,
            'teacher_since' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
