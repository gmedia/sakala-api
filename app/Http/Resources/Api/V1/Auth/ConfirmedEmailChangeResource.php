<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Auth;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ConfirmedEmailChangeResource extends JsonResource
{
    public function __construct()
    {
        parent::__construct(null);
    }

    /** @return array{email_changed: true} */
    public function toArray(Request $request): array
    {
        return [
            /** Always true: the new address is the account's email now. It is not in the answer. */
            'email_changed' => true,
        ];
    }
}
