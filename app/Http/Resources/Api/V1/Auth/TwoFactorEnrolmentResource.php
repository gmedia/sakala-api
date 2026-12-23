<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Auth;

use App\Data\Auth\TwoFactorEnrolmentData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TwoFactorEnrolmentData */
final class TwoFactorEnrolmentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string Base32, for typing into the app by hand. */
            'secret' => $this->secret,
            /** @var string The `otpauth://` address to show as a QR code. */
            'otpauth_uri' => $this->otpauthUri,
            /** @var string When the secret stops waiting for its first code. */
            'expires_at' => $this->expiresAt->toAtomString(),
        ];
    }
}
