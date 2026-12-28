<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Abuse;

use App\Rules\PlainText;
use App\Services\Abuse\AbuseReportRules;
use Illuminate\Foundation\Http\FormRequest;

final class AbuseReportNoteRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** For admins only; kept in the timeline. */
            'note' => ['required', 'string', 'max:'.AbuseReportRules::MAX_NOTE_LENGTH, new PlainText],
        ];
    }

    public function note(): string
    {
        return $this->string('note')->toString();
    }
}
