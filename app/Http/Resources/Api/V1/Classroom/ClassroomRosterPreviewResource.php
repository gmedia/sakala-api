<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Classroom\ClassroomRosterReviewData;
use App\Data\Classroom\ClassroomRosterRowResultData;
use App\Enums\ClassroomRosterIssue;
use App\Enums\ClassroomRosterRowStatus;
use App\Support\Learn\SpreadsheetCell;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What importing a CSV roster would do (ADR-026). Values read from the file
 * that start like a spreadsheet formula carry a leading `'` here, so pasting
 * or exporting them cannot run a formula.
 *
 * @mixin ClassroomRosterReviewData
 *
 * @property ClassroomRosterReviewData $resource
 */
final class ClassroomRosterPreviewResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $review = $this->resource;

        return [
            /**
             * The separator the file uses.
             *
             * @var ','|';'
             */
            'delimiter' => $review->delimiter,
            /** Data rows read, blank rows excluded. */
            'rows_count' => count($review->rows),
            /** Rows importing would invite. */
            'ready_count' => $review->count(ClassroomRosterRowStatus::Ready),
            /** Rows already on the roster, left alone. */
            'skipped_count' => $review->count(ClassroomRosterRowStatus::Skipped),
            /** Rows with a problem, left out. */
            'invalid_count' => $review->count(ClassroomRosterRowStatus::Invalid),
            /** Places left in the class now: the limit minus active participants and live invitations. */
            'places_left' => $review->placesLeft,
            /** Whether every ready row fits; importing is refused with `CLASSROOM_FULL` otherwise. */
            'fits' => $review->fits(),
            /**
             * Every data row, in file order. `line` is the row number a spreadsheet shows (the header is 1).
             * `issues` lists every problem of an invalid row, or the reason a row is skipped; empty when ready.
             *
             * @var list<array{line: int, status: 'ready'|'skipped'|'invalid', issues: list<'malformed'|'name_missing'|'name_too_long'|'email_missing'|'email_invalid'|'student_number_invalid'|'duplicate_email'|'duplicate_student_number'|'student_number_taken'|'already_invited'|'already_participant'>, name: string, email: string, student_number: string|null}>
             */
            'rows' => array_map(static fn (ClassroomRosterRowResultData $row): array => [
                'line' => $row->line,
                'status' => $row->status->value,
                'issues' => array_map(static fn (ClassroomRosterIssue $issue): string => $issue->value, $row->issues),
                'name' => (string) SpreadsheetCell::neutralize($row->name),
                'email' => (string) SpreadsheetCell::neutralize($row->email),
                'student_number' => SpreadsheetCell::neutralize($row->studentNumber),
            ], $review->rows),
        ];
    }
}
