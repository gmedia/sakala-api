<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Deployment;

use App\Data\Deployment\DeploymentPaginateData;
use App\Enums\DeploymentLogSource;
use App\Models\ProjectProcess;
use App\Rules\KeysetCursor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class IndexDeploymentLogRequest extends FormRequest
{
    /**
     * Worst case with SAKALA_LOG_MAX_LINE_LENGTH at its 4096 byte default is about
     * 800 KB per response.
     */
    public const MAX_PER_PAGE = 200;

    public function authorize(): bool
    {
        return $this->user()->can('view', $this->route('project'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // `meta.next_cursor` of the previous page, sent with the same `order`.
            'cursor' => ['sometimes', 'string', KeysetCursor::sequence()],
            // Defaults to 6.
            'per_page' => ['sometimes', 'integer', 'between:1,'.self::MAX_PER_PAGE],
            // `asc` (the default) starts from the oldest line; `desc` from the newest, and `next_cursor` then walks back.
            'order' => ['sometimes', 'string', 'in:asc,desc'],
            /**
             * Only lines of one process (ADR-022): a worker name, `job` for scheduled runs, or `web` for the
             * deployment's own lines (build, release command, and web), which carry no process. All lines when absent.
             */
            'process' => ['sometimes', 'string', 'max:'.ProjectProcess::MAX_NAME_LENGTH, 'regex:'.ProjectProcess::NAME_PATTERN],
            // `build` sends the build log alone, without what the app and its scheduled runs printed. All lines when absent.
            'source' => ['sometimes', 'string', Rule::enum(DeploymentLogSource::class)],
        ];
    }

    public function toData(): DeploymentPaginateData
    {
        return new DeploymentPaginateData(
            perPage: $this->integer('per_page', 6),
            cursor: $this->input('cursor'),
            newestFirst: $this->input('order') === 'desc',
            process: $this->filled('process') ? $this->string('process')->toString() : null,
            source: $this->enum('source', DeploymentLogSource::class),
        );
    }
}
