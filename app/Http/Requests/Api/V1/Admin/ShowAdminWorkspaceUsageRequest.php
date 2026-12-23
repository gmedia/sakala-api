<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Usage\UsagePeriodRequest;

/** `can:admin` on the route decides who may read. */
final class ShowAdminWorkspaceUsageRequest extends UsagePeriodRequest {}
