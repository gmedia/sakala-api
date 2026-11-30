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
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['classroom_id', 'user_id', 'role'])]
class ClassroomStaff extends Model
{
    use HasUuids;

    protected $table = 'classroom_staff';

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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
