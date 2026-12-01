<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AssignmentCheckResult;
use App\Enums\AssignmentCheckTrigger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One result of GET <project URL><check_path> (ADR-026). The newest
 * AssignmentRules::CHECKS_KEPT per submission are kept.
 *
 * @property int $id
 * @property string $submission_id
 * @property string|null $deployment_id The deployment that was serving when the check ran.
 * @property AssignmentCheckTrigger $trigger
 * @property AssignmentCheckResult $result
 * @property int|null $http_status Null when unreachable.
 * @property int $duration_ms
 * @property CarbonImmutable $checked_at
 */
#[Fillable(['submission_id', 'deployment_id', 'trigger', 'result', 'http_status', 'duration_ms', 'checked_at'])]
class AssignmentCheck extends Model
{
    public $timestamps = false;

    /** @return BelongsTo<AssignmentSubmission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(AssignmentSubmission::class, 'submission_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'trigger' => AssignmentCheckTrigger::class,
            'result' => AssignmentCheckResult::class,
            'http_status' => 'integer',
            'duration_ms' => 'integer',
            'checked_at' => 'immutable_datetime',
        ];
    }
}
