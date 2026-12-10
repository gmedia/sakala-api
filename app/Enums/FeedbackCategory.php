<?php

declare(strict_types=1);

namespace App\Enums;

enum FeedbackCategory: string
{
    case General = 'general';
    case Bug = 'bug';
    case FeatureRequest = 'feature_request';
    case Experience = 'experience';
    case Performance = 'performance';

    /**
     * The teacher survey at the end of a class (ADR-026, design section 13). Written only through
     * `PUT app/classrooms/{classroom}/survey`, never through `POST app/feedback`.
     */
    case LearnPilot = 'learn_pilot';

    /** @return list<self> Categories anyone may send through the general feedback form. */
    public static function general(): array
    {
        $general = [];

        foreach (self::cases() as $category) {
            if ($category !== self::LearnPilot) {
                $general[] = $category;
            }
        }

        return $general;
    }
}
