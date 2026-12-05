<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What one project's runtime lines used of its budget on one UTC day
 * (RuntimeLogBudget).
 *
 * @property int $id
 * @property string $project_id
 * @property string $day The UTC day, `YYYY-MM-DD`; kept a string so SQLite and PostgreSQL compare it alike.
 * @property int $bytes Runtime bytes stored that day.
 * @property int $lines Runtime lines stored that day.
 * @property int $dropped_lines Runtime lines acknowledged but not stored because the budget was reached.
 * @property int $dropped_bytes Bytes of those lines.
 * @property Carbon|null $cap_noticed_at When the budget was reached and its notice line stored.
 */
#[Fillable([
    'project_id',
    'day',
    'bytes',
    'lines',
    'dropped_lines',
    'dropped_bytes',
    'cap_noticed_at',
])]
class ProjectRuntimeLogDay extends Model
{
    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'lines' => 'integer',
            'dropped_lines' => 'integer',
            'dropped_bytes' => 'integer',
            'cap_noticed_at' => 'datetime',
        ];
    }
}
