<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Rules\PlainText;
use App\Services\Abuse\AbuseReportRules;
use Illuminate\Foundation\Http\FormRequest;

final class DisableReportedDomainRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** A custom domain of the reported project. */
            'domain_id' => ['required', 'uuid'],
            /** Why; the project's people read it as it is. */
            'reason' => ['required', 'string', 'max:'.AbuseReportRules::MAX_REASON_LENGTH, new PlainText],
        ];
    }

    public function domainId(): string
    {
        return $this->string('domain_id')->toString();
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }
}
