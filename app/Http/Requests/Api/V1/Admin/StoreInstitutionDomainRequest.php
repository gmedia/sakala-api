<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Concerns\RequiresAdminReason;
use Illuminate\Foundation\Http\FormRequest;

/** Create, or update by `domain`, an admin's name or block for a host suffix (ADR-025). */
class StoreInstitutionDomainRequest extends FormRequest
{
    use RequiresAdminReason;

    /** Two or more LDH labels, lowercase ASCII (IDN as punycode), no trailing dot. */
    public const DOMAIN_PATTERN = '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/';

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            ...$this->reasonRules(),
            /**
             * Host or host suffix, for example `kampus.ac.id` or `alumni.kampus.ac.id`. Lowercased; IDN as punycode.
             * A block covers the domain and every host under it.
             */
            'domain' => ['required', 'string', 'max:253', 'regex:'.self::DOMAIN_PATTERN],
            ...$this->changeRules(),
        ];
    }

    /** @return array<string, array<int, mixed>> */
    protected function changeRules(): array
    {
        return [
            /** Display name of the institution; `null` shows the domain. */
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            /** `true` refuses new requests and confirmations for addresses under the domain; verified claims stay. */
            'blocked' => ['sometimes', 'boolean'],
            /** Why the domain is blocked; kept only while it is. */
            'blocked_reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($domain = $this->input('domain'))) {
            $this->merge(['domain' => trim(strtolower(trim($domain)), '.')]);
        }
    }

    public function domain(): string
    {
        return $this->string('domain')->toString();
    }

    /** @return array{name?: string|null, blocked?: bool, blocked_reason?: string|null} */
    public function changes(): array
    {
        $changes = [];

        if ($this->has('name')) {
            $name = $this->input('name');
            $changes['name'] = is_string($name) && trim($name) !== '' ? trim($name) : null;
        }

        if ($this->has('blocked')) {
            $changes['blocked'] = $this->boolean('blocked');
        }

        if ($this->has('blocked_reason')) {
            $reason = $this->input('blocked_reason');
            $changes['blocked_reason'] = is_string($reason) && trim($reason) !== '' ? trim($reason) : null;
        }

        return $changes;
    }
}
