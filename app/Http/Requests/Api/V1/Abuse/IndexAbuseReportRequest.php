<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Data\Abuse\AbuseReportFilterData;
use App\Enums\AbuseReportCategory;
use App\Enums\AbuseReportSource;
use App\Enums\AbuseReportStatus;
use App\Http\Requests\Concerns\PaginatesAdminList;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class IndexAbuseReportRequest extends FormRequest
{
    use PaginatesAdminList;

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            /** Matches the reference or the reported host, case-insensitively. */
            'search' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', 'string', Rule::enum(AbuseReportStatus::class)],
            /** `1` for `new` and `triaging`, `0` for closed reports. */
            'open' => ['sometimes', 'boolean'],
            'source' => ['sometimes', 'string', Rule::enum(AbuseReportSource::class)],
            'category' => ['sometimes', 'string', Rule::enum(AbuseReportCategory::class)],
            /** `0` for reports whose address belongs to no project. */
            'matched' => ['sometimes', 'boolean'],
            'project_id' => ['sometimes', 'uuid'],
        ];
    }

    public function toData(): AbuseReportFilterData
    {
        return new AbuseReportFilterData(
            page: $this->page(),
            perPage: $this->perPage(),
            search: $this->search(),
            status: $this->enum('status', AbuseReportStatus::class),
            open: $this->has('open') ? $this->boolean('open') : null,
            source: $this->enum('source', AbuseReportSource::class),
            category: $this->enum('category', AbuseReportCategory::class),
            matched: $this->has('matched') ? $this->boolean('matched') : null,
            projectId: $this->filled('project_id') ? $this->string('project_id')->toString() : null,
        );
    }
}
