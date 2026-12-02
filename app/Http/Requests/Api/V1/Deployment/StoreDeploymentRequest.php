<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Deployment;

use App\Data\Deployment\CreateDeploymentData;
use App\Data\Runtime\RuntimeResourceLimitsData;
use App\Http\Requests\Concerns\ExplainsProjectSuspension;
use App\Support\GitHub\CommitReference;
use Illuminate\Foundation\Http\FormRequest;

final class StoreDeploymentRequest extends FormRequest
{
    use ExplainsProjectSuspension;

    public function authorize(): bool
    {
        return $this->user()->can('deploy', $this->route('project'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'branch' => ['required', 'string', 'max:255'],
            'resources' => ['nullable', 'array'],
            'resources.memory_mb' => ['nullable', 'integer', 'min:1'],
            'resources.cpu_millis' => ['nullable', 'integer', 'min:1'],
            'resources.pids_limit' => ['nullable', 'integer', 'min:1'],
            /**
             * `true` always builds a fresh image. Without it, a deployment of the
             * live commit with no build-affecting change reuses the live image.
             * Defaults to `false`.
             */
            'force_build' => ['sometimes', 'boolean'],
            /**
             * Deploy this commit instead of the branch head: a Git SHA, 7 to 40
             * hexadecimal characters, in the history of `branch`. The response's
             * `commit_sha` is the full SHA. Omit it to deploy the branch head.
             */
            'commit_sha' => ['sometimes', 'nullable', 'string', 'regex:'.CommitReference::PATTERN],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'commit_sha.regex' => 'SHA commit harus 7 sampai 40 karakter heksadesimal (0-9, a-f), seperti yang tampil di GitHub.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $commit = $this->input('commit_sha');

        if (is_string($commit)) {
            $this->merge(['commit_sha' => CommitReference::normalize($commit)]);
        }
    }

    public function getIdempotencyKey(): ?string
    {
        $key = $this->header('Idempotency-Key');

        return is_string($key) && ! empty($key) ? $key : null;
    }

    public function toData(): CreateDeploymentData
    {
        $branch = (string) $this->validated('branch');
        $idempotencyKey = $this->getIdempotencyKey();
        $resources = $this->validated('resources');
        $commit = $this->validated('commit_sha');
        $requestedResources = is_array($resources)
            ? RuntimeResourceLimitsData::fromArray($resources)
            : null;

        return new CreateDeploymentData(
            branch: $branch,
            idempotencyKey: $idempotencyKey,
            requested_resources: $requestedResources,
            forceBuild: (bool) $this->validated('force_build', false),
            requestedCommit: is_string($commit) && $commit !== '' ? $commit : null,
        );
    }
}
