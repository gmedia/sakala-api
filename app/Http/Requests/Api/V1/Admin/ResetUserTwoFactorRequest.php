<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Concerns\RequiresAdminReason;
use Illuminate\Foundation\Http\FormRequest;

final class ResetUserTwoFactorRequest extends FormRequest
{
    use RequiresAdminReason;

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return $this->reasonRules();
    }
}
