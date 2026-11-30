<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * An admin's note on a host suffix (ADR-025): a display name for an
 * institution, and a block. A block matches the domain and every host under
 * it, so `alumni.kampus.ac.id` can be blocked without `kampus.ac.id`. Without
 * a row, an institution is known by its domain.
 *
 * @property string $id
 * @property string $domain Lowercase ASCII host or host suffix.
 * @property string|null $name
 * @property CarbonImmutable|null $blocked_at
 * @property string|null $blocked_reason
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['domain', 'name', 'blocked_at', 'blocked_reason'])]
class InstitutionDomain extends Model
{
    use HasUuids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'blocked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
