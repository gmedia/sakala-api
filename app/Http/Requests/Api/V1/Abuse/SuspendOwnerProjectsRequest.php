<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Http\Requests\Api\V1\Admin\ProjectControlRequest;

final class SuspendOwnerProjectsRequest extends ProjectControlRequest
{
    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** One of `owners` in the report detail. */
            'user_id' => ['required', 'integer', 'min:1'],
        ];
    }

    public function ownerId(): int
    {
        return $this->integer('user_id');
    }
}
