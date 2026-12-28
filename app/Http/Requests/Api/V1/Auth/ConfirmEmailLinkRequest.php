<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Auth;

use App\Exceptions\Auth\EmailLinkInvalidException;
use App\Services\Auth\EmailLinkConfirmation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The query the Console's confirmation page was opened with, POSTed back
 * unchanged. Its signature, which also carries the expiry, stands in for a
 * session.
 */
final class ConfirmEmailLinkRequest extends FormRequest
{
    /** @throws EmailLinkInvalidException */
    public function authorize(): bool
    {
        if (! $this->hasValidRelativeSignature()) {
            throw new EmailLinkInvalidException;
        }

        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            /** @query */
            'user' => ['required', 'integer', 'min:1'],
            /** @query */
            'hash' => ['required', 'string'],
        ];
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return (array) $this->query();
    }

    public function userId(): int
    {
        return (int) $this->validated('user');
    }

    public function emailHash(): string
    {
        return (string) $this->validated('hash');
    }

    public function campusAnnounced(): bool
    {
        return $this->query(EmailLinkConfirmation::CAMPUS_PARAMETER) === '1';
    }
}
