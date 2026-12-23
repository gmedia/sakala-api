<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Usage;

/** Every member may read the workspace's usage, as with its limits; for a class seat its participant and the class staff. */
final class ShowWorkspaceUsageRequest extends UsagePeriodRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('view', $this->route('workspace'));
    }
}
