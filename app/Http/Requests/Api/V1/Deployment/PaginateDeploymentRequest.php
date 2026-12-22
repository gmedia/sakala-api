<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Deployment;

use App\Data\Deployment\DeploymentPaginateData;
use App\Rules\KeysetCursor;
use Illuminate\Foundation\Http\FormRequest;

final class PaginateDeploymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('view', $this->route('project'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // `meta.next_cursor` of the previous page.
            'cursor' => ['sometimes', 'string', KeysetCursor::sequence()],
            // Defaults to 6.
            'per_page' => ['sometimes', 'integer', 'between:1,10'],
        ];
    }

    public function toData(): DeploymentPaginateData
    {
        return new DeploymentPaginateData(
            perPage: $this->integer('per_page', 6),
            cursor: $this->input('cursor'),
        );
    }
}
