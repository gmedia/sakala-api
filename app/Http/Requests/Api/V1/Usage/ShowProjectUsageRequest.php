<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Usage;

/** Reading usage takes the same rights as viewing the project. */
final class ShowProjectUsageRequest extends UsagePeriodRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('view', $this->route('project'));
    }
}
