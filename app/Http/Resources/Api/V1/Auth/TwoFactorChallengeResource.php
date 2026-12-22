<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Auth;

use App\Data\Auth\PendingTwoFactorLoginData;
use App\Enums\LoginMethod;
use App\Enums\TwoFactorMethod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PendingTwoFactorLoginData */
final class TwoFactorChallengeResource extends JsonResource
{
    public const string CODE = 'TWO_FACTOR_REQUIRED';

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var 'TWO_FACTOR_REQUIRED' */
            'code' => self::CODE,
            /** @var list<TwoFactorMethod> What the challenge accepts. */
            'methods' => array_map(static fn (TwoFactorMethod $method): string => $method->value, $this->methods()),
            /** @var LoginMethod How the first step was passed. */
            'via' => $this->loginMethod->value,
            /** @var int Seconds left before the login has to start again. */
            'expires_in' => $this->expiresInSeconds(),
        ];
    }
}
