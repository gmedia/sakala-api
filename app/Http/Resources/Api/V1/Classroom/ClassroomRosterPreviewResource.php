<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1\Classroom;

use App\Data\Classroom\ClassroomRosterReviewData;
use App\Data\Classroom\ClassroomRosterRowResultData;
use App\Enums\ClassroomRosterIssue;
use App\Enums\ClassroomRosterRowStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What importing a CSV roster would do (ADR-026). Values read from the file
 * come back exactly as written: JSON is not a spreadsheet, so a value that
 * starts like a formula is plain text here, and the Console renders it as
 * text. A CSV export must escape it with \App\Support\Learn\SpreadsheetCell::neutralize().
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
            // `status` and `issues` name the PHP enums, so the OpenAPI document lists every case without this
            // line being edited (tests/Feature/Api/V1/Classroom/ClassroomOpenApiEnumTest.php).
            /**
             * Every data row, in file order. `line` is the row number a spreadsheet shows (the header is 1).
             * `issues` lists every problem of an invalid row, or the reason a row is skipped; empty when ready.
             * `name`, `email` (lower-cased), and `student_number` are the values of the file as written, also when
             * they start like a spreadsheet formula.
             *
             * @var list<array{line: int, status: ClassroomRosterRowStatus, issues: list<ClassroomRosterIssue>, name: string, email: string, student_number: string|null}>
             */
            'rows' => array_map(static fn (ClassroomRosterRowResultData $row): array => [
                'line' => $row->line,
                'status' => $row->status->value,
                'issues' => array_map(static fn (ClassroomRosterIssue $issue): string => $issue->value, $row->issues),
                'name' => $row->name,
                'email' => $row->email,
                'student_number' => $row->studentNumber,
            ], $review->rows),
        ];
    }
}
