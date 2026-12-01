<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Classroom;

use App\Actions\Classroom\SaveClassroomSurveyAction;
use App\Data\Learn\ClassroomSurveyData;
use App\Exceptions\Classroom\ClassroomSurveyNotEligibleException;
use App\Exceptions\Classroom\ClassroomSurveyNotOpenException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Classroom\SaveClassroomSurveyRequest;
use App\Http\Resources\Api\V1\Classroom\ClassroomSurveyResource;
use App\Models\Classroom;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The three-question survey for teachers when their class ends (ADR-026, design section 13), stored as the
 * teacher's `learn_pilot` feedback for the class. Teachers of the class only; mentors and everyone else get 403.
 * 404 while `SAKALA_LEARN_ENABLED` is off.
 */
final class ClassroomSurveyController extends Controller
{
    /**
     * Whether the survey is open, and the caller's own answer.
     *
     * @scramble-return ClassroomSurveyResource
     */
    public function show(Request $request, Classroom $classroom): ClassroomSurveyResource
    {
        Gate::authorize('update', $classroom);

        /** @var User $user */
        $user = $request->user();

        return new ClassroomSurveyResource(new ClassroomSurveyData($classroom, SaveClassroomSurveyAction::answerOf($user, $classroom), SaveClassroomSurveyAction::taught($user, $classroom)));
    }

    /**
     * Answer the survey, or change the answer. One answer per teacher per class; sending it again replaces it.
     * Open once the class has ended, for teachers who taught it before it ended.
     *
     * @throws ClassroomSurveyNotOpenException
     * @throws ClassroomSurveyNotEligibleException
     *
     * @scramble-return ClassroomSurveyResource
     */
    public function update(SaveClassroomSurveyRequest $request, Classroom $classroom, SaveClassroomSurveyAction $action): ClassroomSurveyResource
    {
        /** @var User $user */
        $user = $request->user();

        return new ClassroomSurveyResource(new ClassroomSurveyData($classroom, $action->handle($user, $classroom, $request->toData()), eligible: true));
    }
}
