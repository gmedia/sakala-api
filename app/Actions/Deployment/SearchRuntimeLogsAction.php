<?php

declare(strict_types=1);

namespace App\Actions\Deployment;

use App\Data\Deployment\RuntimeLogSearchResultData;
use App\Data\Deployment\SearchRuntimeLogsData;
use App\Exceptions\Deployment\LogSearchTooBroadException;
use App\Models\DeploymentLog;
use App\Models\Project;
use App\Models\ProjectProcess;
use App\Rules\KeysetCursor;
use App\Services\Deployment\RuntimeLogBudget;
use App\Services\Deployment\RuntimeLogPolicy;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Searches one project's runtime lines in a time window, newest first, with
 * a keyset cursor on `recorded_at desc, id desc`
 * (deployment_logs_runtime_search_idx). The scan is bounded by project and
 * window, and by a statement timeout on PostgreSQL: a search that runs
 * longer answers LOG_SEARCH_TOO_BROAD instead of holding a connection.
 */
final class SearchRuntimeLogsAction
{
    /**
     * SQLSTATEs of a date-time PostgreSQL cannot read (`invalid_datetime_format`,
     * `datetime_field_overflow`). The request already checks the cursor's
     * time; this only keeps a value that slips past from becoming a 500.
     */
    private const INVALID_DATETIME_SQLSTATES = ['22007', '22008'];

    /** LIKE escape character; `%`, `_`, and itself are escaped with it. */
    private const LIKE_ESCAPE = '\\';

    public function __construct(
        private readonly RuntimeLogPolicy $policy,
        private readonly RuntimeLogBudget $budget,
    ) {}

    /**
     * @throws LogSearchTooBroadException
     */
    public function handle(Project $project, SearchRuntimeLogsData $data): RuntimeLogSearchResultData
    {
        try {
            $lines = DB::transaction(function () use ($project, $data): CursorPaginator {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement(sprintf('SET LOCAL statement_timeout = %d', $this->policy->searchTimeoutMs()));
                }

                return $this->query($project, $data)
                    ->with('deployment:id,sequence')
                    ->orderByDesc('recorded_at')
                    ->orderByDesc('id')
                    ->cursorPaginate(
                        perPage: $data->perPage,
                        columns: ['id', 'deployment_id', 'sequence', 'stream', 'process', 'message', 'recorded_at'],
                        cursor: $data->cursor,
                    );
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === LogSearchTooBroadException::QUERY_CANCELED_SQLSTATE) {
                throw new LogSearchTooBroadException($exception);
            }

            if (in_array($exception->getCode(), self::INVALID_DATETIME_SQLSTATES, true)) {
                throw ValidationException::withMessages([
                    'cursor' => [KeysetCursor::INVALID_MESSAGE],
                ]);
            }

            throw $exception;
        }

        $today = $this->budget->today($project->id);

        return new RuntimeLogSearchResultData(
            lines: $lines,
            window: $data->window,
            retentionDays: $this->policy->retentionDays(),
            day: $this->policy->day(),
            limitBytes: $this->policy->dailyBytes(),
            usedBytes: $today === null ? 0 : $today->bytes,
            droppedLines: $today === null ? 0 : $today->dropped_lines,
        );
    }

    /** @return Builder<DeploymentLog> */
    private function query(Project $project, SearchRuntimeLogsData $data): Builder
    {
        $like = DB::getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

        return DeploymentLog::query()
            ->where('project_id', $project->id)
            ->where('runtime', true)
            ->where('recorded_at', '>=', $data->window->since)
            ->where('recorded_at', '<', $data->window->until)
            // `web` names the deployment's own lines, which carry no process.
            ->when($data->process === ProjectProcess::WEB_PROCESS, fn (Builder $query) => $query->whereNull('process'))
            ->when($data->process !== null && $data->process !== ProjectProcess::WEB_PROCESS, fn (Builder $query) => $query->where('process', $data->process))
            ->when($data->stream !== null, fn (Builder $query) => $query->where('stream', $data->stream))
            ->when($data->deploymentId !== null, fn (Builder $query) => $query->where('deployment_id', $data->deploymentId))
            ->when($data->query !== null, fn (Builder $query) => $query->whereRaw(
                "message {$like} ? ESCAPE '".self::LIKE_ESCAPE."'",
                ['%'.$this->escapeLike((string) $data->query).'%'],
            ))
            ->when(! $data->includeProbes, fn (Builder $query) => $query->whereRaw(
                "message NOT {$like} ?",
                ['%'.RuntimeLogPolicy::PROBE_MARKER.'%'],
            ));
    }

    private function escapeLike(string $value): string
    {
        return str_replace(
            [self::LIKE_ESCAPE, '%', '_'],
            [self::LIKE_ESCAPE.self::LIKE_ESCAPE, self::LIKE_ESCAPE.'%', self::LIKE_ESCAPE.'_'],
            $value,
        );
    }
}
