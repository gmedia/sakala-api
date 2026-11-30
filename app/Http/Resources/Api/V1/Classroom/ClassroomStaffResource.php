<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Models\ClassroomStaff;
use App\Support\User\AvatarUrlResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A teacher or mentor of a class, for its staff. No email address.
 *
 * @mixin ClassroomStaff
 *
 * @property ClassroomStaff $resource
 */
final class ClassroomStaffResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $user = $this->resource->user;

        return [
            /** The staff row ID used by PATCH and DELETE on staff. */
            'id' => $this->resource->id,
            /** `teacher` manages the class; `mentor` reads it. Both are viewers in every class seat. */
            'role' => $this->resource->role->value,
            /** When the person became staff of this class. */
            'added_at' => $this->resource->created_at?->toAtomString(),
            /** @var array{id: int, name: string, username: string, avatar_url: string|null} */
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'avatar_url' => app(AvatarUrlResolver::class)->resolve($user),
            ],
        ];
    }
}
