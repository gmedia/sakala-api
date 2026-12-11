<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Project;

use App\Data\Project\CreateProjectData;
use App\Enums\GithubRepositorySource;
use App\Http\Requests\Concerns\ValidatesBuildConfiguration;
use App\Models\Project;
use App\Models\Workspace;
use App\Rules\GitBranchName;
use App\Rules\GithubRepositoryUrl;
use App\Support\GitHub\RepositoryParser;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class StoreProjectRequest extends FormRequest
{
    use ValidatesBuildConfiguration;

    protected function receivesPushWebhooks(): bool
    {
        return $this->input('repository.type') === GithubRepositorySource::GithubInstallation->value;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('repository') && $this->has('repository_url')) {
            $this->merge(['repository' => [
                'type' => GithubRepositorySource::PublicUrl->value,
                'url' => $this->input('repository_url'),
            ]]);
        }

        $this->fillBranchFromRepositoryUrl();
    }

    /**
     * A `.../tree/<branch>` address names the branch too: it fills `branch`
     * when the caller sent none. A branch the caller sent always wins.
     */
    private function fillBranchFromRepositoryUrl(): void
    {
        $url = $this->input('repository.url');

        if ($this->input('repository.type') !== GithubRepositorySource::PublicUrl->value
            || ! is_string($url)
            || ! in_array($this->input('branch'), [null, ''], true)) {
            return;
        }

        try {
            $branch = app(RepositoryParser::class)->parse($url)->branch;
        } catch (InvalidArgumentException) {
            return; // The url rule answers with the reason.
        }

        if ($branch !== null) {
            $this->merge(['branch' => $branch]);
        }
    }

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        if (! $this->user()->can('create', Project::class)) {
            return false;
        }

        // Unknown IDs fall through to validation; a workspace the caller cannot
        // create projects in is the generic 403, like another person's project.
        $workspaceId = $this->input('workspace_id');
        $workspace = is_string($workspaceId) && Str::isUuid($workspaceId)
            ? Workspace::query()->find($workspaceId)
            : null;

        return $workspace === null || $this->user()->can('createProject', $workspace);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            //
            'name' => ['required', 'string', 'max:120'],
            'repository' => ['required', 'array'],
            'repository.type' => ['required', 'string', 'in:public_url,github_installation'],
            'repository.url' => ['bail', 'required_if:repository.type,public_url', 'prohibited_unless:repository.type,public_url', 'string', 'max:255', new GithubRepositoryUrl],
            'repository.installation_id' => ['required_if:repository.type,github_installation', 'prohibited_unless:repository.type,github_installation', 'uuid'],
            'repository.repository_id' => ['required_if:repository.type,github_installation', 'prohibited_unless:repository.type,github_installation', 'integer', 'min:1'],
            'branch' => ['required', 'string', 'max:255', new GitBranchName],
            // Optional: without it the project goes to the caller's personal workspace.
            'workspace_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('workspaces', 'id')],
            ...$this->buildConfigurationRules(),
        ];
    }

    public function toData(): CreateProjectData
    {
        $name = $this->validated('name');
        $branch = $this->validated('branch');
        $repository = $this->validated('repository');

        return new CreateProjectData(
            name: $name,
            branch: $branch,
            repositorySource: GithubRepositorySource::from($repository['type']),
            repositoryUrl: $repository['url'] ?? null,
            githubInstallationId: $repository['installation_id'] ?? null,
            githubRepositoryId: isset($repository['repository_id']) ? (int) $repository['repository_id'] : null,
            buildConfiguration: $this->buildConfiguration(),
            autoDeploy: $this->boolean('auto_deploy'),
            workspaceId: $this->validated('workspace_id'),
        );
    }
}
