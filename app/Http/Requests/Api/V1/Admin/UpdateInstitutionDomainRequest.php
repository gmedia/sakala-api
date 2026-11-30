<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

/** Change the name or block of an institution domain; the domain itself never changes. */
final class UpdateInstitutionDomainRequest extends StoreInstitutionDomainRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            ...$this->reasonRules(),
            ...$this->changeRules(),
        ];
    }
}
