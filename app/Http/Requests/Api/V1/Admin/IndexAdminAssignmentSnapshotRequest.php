<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use App\Data\Admin\AdminAssignmentSnapshotFilterData;
use App\Http\Requests\Concerns\PaginatesAdminList;
use Illuminate\Foundation\Http\FormRequest;

final class IndexAdminAssignmentSnapshotRequest extends FormRequest
{
    use PaginatesAdminList;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            /** Snapshots of one class. A deleted class's snapshots have no class ID left and only match the other filters. */
            'classroom_id' => ['sometimes', 'string', 'uuid'],
            /** Snapshots of one host team's classes. */
            'host_workspace_id' => ['sometimes', 'string', 'uuid'],
        ];
    }

    public function toData(): AdminAssignmentSnapshotFilterData
    {
        return new AdminAssignmentSnapshotFilterData(
            page: $this->page(),
            perPage: $this->perPage(),
            classroomId: $this->filled('classroom_id') ? strtolower($this->string('classroom_id')->toString()) : null,
            hostWorkspaceId: $this->filled('host_workspace_id') ? strtolower($this->string('host_workspace_id')->toString()) : null,
        );
    }
}
