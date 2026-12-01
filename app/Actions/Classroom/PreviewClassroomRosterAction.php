<?php

declare(strict_types=1);

namespace App\Actions\Classroom;

use App\Data\Classroom\ClassroomRosterReviewData;
use App\Exceptions\Classroom\ClassroomArchivedException;
use App\Exceptions\Classroom\ClassroomRosterInvalidException;
use App\Models\Classroom;
use App\Services\Learn\ClassroomRosterParser;
use App\Services\Learn\ClassroomRosterReview;

/**
 * Checks a CSV roster without inviting anyone (ADR-026): what importing the
 * same file now would do to every row, and how many places are left. Nothing
 * is stored and nothing is sent.
 */
final class PreviewClassroomRosterAction
{
    public function __construct(
        private readonly ClassroomRosterParser $parser,
        private readonly ClassroomRosterReview $review,
    ) {}

    /**
     * @throws ClassroomArchivedException
     * @throws ClassroomRosterInvalidException
     */
    public function handle(Classroom $classroom, string $contents): ClassroomRosterReviewData
    {
        if (! $classroom->acceptsParticipants()) {
            throw new ClassroomArchivedException;
        }

        return $this->review->review($classroom, $this->parser->parse($contents));
    }
}
