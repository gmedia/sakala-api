<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Http\Requests\Api\V1\Admin\ProjectControlRequest;

/** `reason` as in `admin/projects/{project}/suspend`: the project's people read it as it is. */
final class SuspendReportedProjectRequest extends ProjectControlRequest {}
