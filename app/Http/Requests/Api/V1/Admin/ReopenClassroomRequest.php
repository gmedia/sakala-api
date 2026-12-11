<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Concerns\RequiresAdminReason;
use App\Services\Learn\ClassroomRules;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/** An admin opens an ended class again with a new end date (ADR-026, slice A6). */
final class ReopenClassroomRequest extends FormRequest
{
    use RequiresAdminReason;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** The new end of the class, ISO 8601: in the future, at most 366 days ahead. Stored in UTC; without an offset the time is read as UTC. */
            'ends_at' => ['required', 'date', 'after:now', 'before:+'.ClassroomRules::MAX_DURATION_DAYS.' days'],
            ...$this->reasonRules(),
        ];
    }

    public function endsAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('ends_at')->toString())->utc();
    }
}
