<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Notification;

use App\Rules\PageNumber;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class IndexNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, ValidationRule|string>> */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', new PageNumber],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
            'unread' => ['sometimes', 'boolean'],
        ];
    }
}
