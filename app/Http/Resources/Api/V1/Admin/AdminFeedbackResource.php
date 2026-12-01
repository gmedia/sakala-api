<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Admin;

use App\Enums\FeedbackCategory;
use App\Models\Feedback;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Feedback
 *
 * @property Feedback $resource
 */
final class AdminFeedbackResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $feedback = $this->resource;
        $user = $feedback->user;
        $project = $feedback->project_id === null ? null : $feedback->project;

        return [
            'id' => $feedback->id,
            /**
             * `general`, `bug`, `feature_request`, `experience`, `performance`, or `learn_pilot` for a teacher's
             * end-of-class survey (ADR-026), whose answers are in `survey`.
             */
            'category' => $feedback->category->value,
            /** `open`, `acknowledged`, or `resolved`. */
            'status' => $feedback->status->value,
            /** Written by the user: show it as text, not HTML. For `learn_pilot`, the suggestion, possibly empty. */
            'message' => $feedback->message,
            /** Whether the user agreed to be contacted about it. */
            'consent' => $feedback->consent,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
            ],
            'project' => $project === null ? null : [
                'id' => $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
                'deleted' => $project->trashed(),
            ],
            'deployment_id' => $feedback->deployment_id,
            /**
             * The teacher survey answers for `learn_pilot`; null for every other category. `classroom_id` and
             * `classroom_name` are null once the class is deleted.
             */
            'survey' => $feedback->category !== FeedbackCategory::LearnPilot ? null : [
                'classroom_id' => $feedback->classroom_id,
                'classroom_name' => $feedback->classroom_id === null ? null : $feedback->classroom?->name,
                'reuse' => $feedback->survey_reuse,
                'technical_questions' => $feedback->survey_question_trend,
            ],
            'created_at' => $feedback->created_at?->toAtomString(),
            'updated_at' => $feedback->updated_at?->toAtomString(),
        ];
    }
}
