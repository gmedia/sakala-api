<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Http\Requests\Api\V1\Admin\ProjectControlRequest;

/** `reason` as in `admin/projects/{project}/suspend`: the project's people read it as it is. */
final class SuspendReportedProjectRequest extends ProjectControlRequest
{
    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** `project.id` as the admin saw it, so a report matched to another project meanwhile suspends nothing. */
            'project_id' => ['required', 'uuid'],
        ];
    }

    public function projectId(): string
    {
        return $this->string('project_id')->toString();
    }
}
