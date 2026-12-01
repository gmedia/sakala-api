<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Models\Assignment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An assignment (ADR-026, slice A3), the same for staff and participants.
 * Holds no grade, score, or grading comment.
 *
 * @mixin Assignment
 *
 * @property Assignment $resource
 */
final class AssignmentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $assignment = $this->resource;

        return [
            'id' => $assignment->id,
            'classroom_id' => $assignment->classroom_id,
            /** Up to 120 characters. */
            'title' => $assignment->title,
            /** Plain text, up to 2,000 characters; render it as text, never as HTML. Null when none. */
            'description' => $assignment->description,
            /** `owner/repo` on GitHub to start from; null without a template. */
            'template_repository' => $assignment->template_repository,
            /** `https://github.com/<owner>/<repo>`; null without a template. */
            'template_url' => $assignment->templateUrl(),
            /** GitHub's "Use this template" page, `https://github.com/<owner>/<repo>/generate`; null without a template. */
            'template_generate_url' => $assignment->templateGenerateUrl(),
            /** The path that must answer 2xx on the project's own platform address. */
            'check_path' => $assignment->check_path,
            /** When work is due. */
            'due_at' => $assignment->due_at->toAtomString(),
            /** Whether submitting after `due_at` is taken (and marked late). */
            'allows_late' => $assignment->allows_late,
            /** Order in the class, from 1. */
            'position' => $assignment->position,
            'created_at' => $assignment->created_at?->toAtomString(),
            'updated_at' => $assignment->updated_at?->toAtomString(),
        ];
    }
}
