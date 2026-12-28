<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Rules\PlainText;
use App\Services\Abuse\AbuseReportRules;
use Illuminate\Foundation\Http\FormRequest;

final class LockReportedValkeyRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** A Valkey store in the reported project's workspace. */
            'valkey_id' => ['required', 'uuid'],
            /** Why, for the audit trail. */
            'reason' => ['required', 'string', 'max:'.AbuseReportRules::MAX_REASON_LENGTH, new PlainText],
        ];
    }

    public function valkeyId(): string
    {
        return $this->string('valkey_id')->toString();
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
