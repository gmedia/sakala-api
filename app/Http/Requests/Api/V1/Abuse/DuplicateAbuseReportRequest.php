<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Rules\PlainText;
use App\Services\Abuse\AbuseReportRules;
use Illuminate\Foundation\Http\FormRequest;

final class DuplicateAbuseReportRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** The report that covers this one, open or closed, but not a duplicate itself. */
            'duplicate_of' => ['required', 'uuid'],
            /** For admins only. */
            'note' => ['nullable', 'string', 'max:'.AbuseReportRules::MAX_NOTE_LENGTH, new PlainText],
        ];
    }

    public function originalId(): string
    {
        return $this->string('duplicate_of')->toString();
    }

    public function note(): ?string
    {
        return $this->filled('note') ? $this->string('note')->toString() : null;
    }
}
