<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Data\Learn\AssignmentSettingsData;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Models\Classroom;
use App\Rules\AssignmentCheckPathRule;
use App\Rules\GithubRepositoryUrl;
use App\Services\Learn\AssignmentRules;
use App\Support\GitHub\RepositoryParser;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreAssignmentRequest extends FormRequest
{
    /** Control and invisible format characters, which a title never needs. */
    protected const TITLE_FORBIDDEN = '/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u';

    /** Control characters other than tab, line feed, and carriage return. */
    protected const DESCRIPTION_FORBIDDEN = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /** @throws ClassroomArchivedException */
    public function authorize(): bool
    {
        $classroom = $this->classroom();

        return $classroom !== null
            && $this->user()?->can('update', $classroom) === true
            && $this->refuseEndedClass($classroom);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /** Up to 120 characters, without control characters. */
            'title' => ['required', 'string', 'max:'.AssignmentRules::TITLE_MAX_LENGTH, 'not_regex:'.self::TITLE_FORBIDDEN],
            ...$this->sharedRules(),
            /** When work is due, ISO 8601: in the future, and not after the class's `ends_at`. Stored in UTC; without an offset the time is read as UTC. */
            'due_at' => ['required', 'date', 'after:now', 'before_or_equal:'.$this->classEnd()],
        ];
    }

    /**
     * Rules both creating and changing an assignment use.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function sharedRules(): array
    {
        return [
            /** Plain text, up to 2,000 characters; shown as text, never as HTML. Null or empty for none. */
            'description' => ['sometimes', 'nullable', 'string', 'max:'.AssignmentRules::DESCRIPTION_MAX_LENGTH, 'not_regex:'.self::DESCRIPTION_FORBIDDEN],
            /**
             * A GitHub repository to start from, in any form the project form accepts (`owner/repo`, its URL, a branch
             * page); stored as `owner/repo`. Null for none.
             */
            'template_repository' => ['sometimes', 'nullable', 'string', 'max:255', new GithubRepositoryUrl],
            /**
             * The path that must answer 2xx, starting with one `/`, up to 200 characters, without a query string,
             * fragment, `@`, `\`, spaces, or `.`/`..` segments, also percent-encoded. Default `/`.
             */
            'check_path' => ['sometimes', 'string', new AssignmentCheckPathRule],
            /** Whether submitting after `due_at` is taken (and marked late). Default true. */
            'allows_late' => ['sometimes', 'boolean'],
        ];
    }

    public function toData(): AssignmentSettingsData
    {
        $attributes = [];
        $validated = $this->validated();

        if (array_key_exists('title', $validated)) {
            $attributes['title'] = trim((string) $validated['title']);
        }

        if (array_key_exists('description', $validated)) {
            $description = trim((string) $validated['description']);
            $attributes['description'] = $description === '' ? null : $description;
        }

        if (array_key_exists('template_repository', $validated)) {
            $template = $validated['template_repository'];
            $attributes['template_repository'] = $template === null || trim((string) $template) === ''
                ? null
                : app(RepositoryParser::class)->parse((string) $template)->repository_full_name;
        }

        if (array_key_exists('check_path', $validated)) {
            $attributes['check_path'] = (string) $validated['check_path'];
        }

        if (array_key_exists('due_at', $validated)) {
            $attributes['due_at'] = CarbonImmutable::parse((string) $validated['due_at'])->utc();
        }

        if (array_key_exists('allows_late', $validated)) {
            $attributes['allows_late'] = filter_var($validated['allows_late'], FILTER_VALIDATE_BOOLEAN);
        }

        return new AssignmentSettingsData($attributes);
    }

    protected function classroom(): ?Classroom
    {
        $classroom = $this->route('classroom');

        return $classroom instanceof Classroom ? $classroom : null;
    }

    /**
     * An ended class answers CLASSROOM_ARCHIVED before validation, for its
     * teachers only (after the policy): `due_at` must not be after the
     * class's end, so validating first would turn every request to an ended
     * class into `422 errors.due_at`. The action decides again under the
     * class row lock.
     *
     * @throws ClassroomArchivedException
     */
    protected function refuseEndedClass(Classroom $classroom): bool
    {
        if (! $classroom->acceptsParticipants()) {
            throw new ClassroomArchivedException;
        }

        return true;
    }

    /** The class's end, for `due_at`. */
    protected function classEnd(): string
    {
        return $this->classroom()?->ends_at->toAtomString() ?? 'now';
    }
}
