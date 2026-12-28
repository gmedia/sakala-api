<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Abuse;

use App\Models\AbuseReport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An appeal as the project's people see it. Which admin decided, the queue's
 * notes, and any report behind the suspension stay out.
 *
 * @property AbuseReport $resource
 */
final class SuspensionAppealResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $appeal = $this->resource;

        return [
            'id' => $appeal->id,
            /** Quote it in an email about this appeal. */
            'reference' => $appeal->reference,
            /** Null while an admin has not decided. `withdrawn`: the project was deleted first. */
            'decision' => $appeal->appeal_decision,
            /** Null once the account that wrote it was deleted with its project. */
            'message' => $appeal->description,
            /**
             * Null once that account is deleted.
             *
             * @var array{id: int, name: string}|null
             */
            'appellant' => $appeal->appellant === null ? null : ['id' => $appeal->appellant->id, 'name' => $appeal->appellant->name],
            /** The admin's answer, as they wrote it; show it as text. Null without one, for example when the suspension was lifted outside the appeal. */
            'decision_message' => $appeal->resolution,
            'decided_at' => $appeal->resolved_at?->toAtomString(),
            /** When the suspension it is about was made. */
            'suspended_at' => $appeal->suspension?->created_at?->toAtomString(),
            'created_at' => $appeal->created_at?->toAtomString(),
        ];
    }
}
