<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Project;

use App\Data\Deployment\RuntimeLogWindowData;
use App\Data\Deployment\SearchRuntimeLogsData;
use App\Enums\LogStream;
use App\Models\ProjectProcess;
use App\Rules\KeysetCursor;
use App\Services\Deployment\RuntimeLogPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Searching runtime logs takes the same rights as viewing the project:
 * owners, members, viewers, and admins.
 */
final class SearchRuntimeLogsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('view', $this->route('project'));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            // Case-insensitive substring of the line; `%`, `_`, and `\` are taken literally. Absent or empty means
            // every line, newest first.
            'q' => ['sometimes', 'nullable', 'string', 'encoding:UTF-8', 'max:'.RuntimeLogPolicy::MAX_QUERY_LENGTH],
            // ISO 8601 date-time. Defaults to 24 hours before `until`, and is moved up to the oldest line kept;
            // the effective value comes back in `meta.window.since`.
            'since' => ['sometimes', 'date'],
            // ISO 8601 date-time, after `since`. Defaults to now. The window may be at most 7 days.
            'until' => ['sometimes', 'date', ...($this->filled('since') ? ['after:since'] : [])],
            // `web` for the deployment's own lines, or a worker name.
            'process' => ['sometimes', 'string', 'max:'.ProjectProcess::MAX_NAME_LENGTH, 'regex:'.ProjectProcess::NAME_PATTERN],
            'stream' => ['sometimes', Rule::enum(LogStream::class)],
            // Only lines of this deployment; one of another project gives an empty list.
            'deployment_id' => ['sometimes', 'uuid'],
            // Defaults to false: lines containing `sakala-uptime` (the uptime probe's requests) are left out.
            'include_probes' => ['sometimes', 'boolean'],
            // Defaults to 100.
            'per_page' => ['sometimes', 'integer', 'between:1,'.RuntimeLogPolicy::MAX_PER_PAGE],
            // `meta.next_cursor` of the previous page, with the same filters.
            'cursor' => ['sometimes', 'string', KeysetCursor::recordedAt()],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if (app(RuntimeLogPolicy::class)->isTooWide($this->window())) {
                    $validator->errors()->add('since', sprintf(
                        'Rentang waktu pencarian paling lama %d hari.',
                        RuntimeLogPolicy::MAX_WINDOW_DAYS,
                    ));
                }
            },
        ];
    }

    public function toData(): SearchRuntimeLogsData
    {
        $query = $this->string('q')->trim()->toString();

        return new SearchRuntimeLogsData(
            window: $this->window(),
            perPage: $this->integer('per_page', RuntimeLogPolicy::DEFAULT_PER_PAGE),
            query: $query === '' ? null : $query,
            process: $this->filled('process') ? $this->string('process')->toString() : null,
            stream: $this->enum('stream', LogStream::class),
            deploymentId: $this->filled('deployment_id') ? $this->string('deployment_id')->toString() : null,
            includeProbes: $this->boolean('include_probes'),
            cursor: $this->filled('cursor') ? $this->string('cursor')->toString() : null,
        );
    }

    private function window(): RuntimeLogWindowData
    {
        return app(RuntimeLogPolicy::class)->window(
            $this->filled('since') ? CarbonImmutable::parse($this->string('since')->toString())->utc() : null,
            $this->filled('until') ? CarbonImmutable::parse($this->string('until')->toString())->utc() : null,
        );
    }
}
