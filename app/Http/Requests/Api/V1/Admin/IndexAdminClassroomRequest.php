<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use App\Data\Admin\AdminClassroomFilterData;
use App\Enums\ClassroomStatus;
use App\Http\Requests\Concerns\PaginatesAdminList;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class IndexAdminClassroomRequest extends FormRequest
{
    use PaginatesAdminList;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            /** Matches the class name, case-insensitively. */
            'search' => ['sometimes', 'string', 'max:255'],
            /** The stored status. A class past `ends_at` stays `active` until the end-of-class sweep moves it; `has_ended` says it. */
            'status' => ['sometimes', 'string', Rule::enum(ClassroomStatus::class)],
            /** Classes of one host team. */
            'host_workspace_id' => ['sometimes', 'string', 'uuid'],
        ];
    }

    public function toData(): AdminClassroomFilterData
    {
        return new AdminClassroomFilterData(
            page: $this->page(),
            perPage: $this->perPage(),
            search: $this->search(),
            status: $this->filled('status') ? ClassroomStatus::from($this->string('status')->toString()) : null,
            hostWorkspaceId: $this->filled('host_workspace_id') ? strtolower($this->string('host_workspace_id')->toString()) : null,
        );
    }
}
