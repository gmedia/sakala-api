<?php

declare(strict_types=1);

namespace App\Data\Learn;

use App\Models\Classroom;
use App\Models\Feedback;

/** The survey of one class as one teacher sees it: whether it is open, and their own answer. */
final readonly class ClassroomSurveyData
{
    public function __construct(
        public Classroom $classroom,
        public ?Feedback $answer,
    ) {}
}
