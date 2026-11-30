<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Data\Classroom\ClassroomRosterFileData;
use App\Data\Classroom\ClassroomRosterRowData;
use App\Enums\ClassroomRosterInvalidReason;
use App\Exceptions\Classroom\ClassroomRosterInvalidException;
use RuntimeException;

/**
 * Reads a CSV roster (ADR-026, design section 5): UTF-8 with or without a
 * BOM, separated by commas or by semicolons (what Excel with an Indonesian
 * locale saves), a header row naming the columns, at most
 * ClassroomRules::ROSTER_MAX_ROWS data rows.
 *
 * The records themselves are read by PHP's fgetcsv (RFC 4180 quoting,
 * quoted separators and line breaks, CRLF); no hand-written splitting. The
 * domain part is small and lives here: which of the two separators the
 * header uses, which columns are which, and the row numbers a spreadsheet
 * shows. Unknown columns are ignored, since campus exports carry many.
 */
final class ClassroomRosterParser
{
    public const DELIMITERS = [',', ';'];

    /** Header names, compared lower-cased and trimmed. */
    public const NAME_COLUMNS = ['nama', 'name'];

    public const EMAIL_COLUMNS = ['email', 'e-mail'];

    public const STUDENT_NUMBER_COLUMNS = ['nim', 'npm', 'nomor'];

    private const UTF8_BOM = "\xEF\xBB\xBF";

    private const ENCLOSURE = '"';

    /** RFC 4180 has no escape character; a doubled quote is the escape. */
    private const NO_ESCAPE = '';

    /**
     * @throws ClassroomRosterInvalidException
     */
    public function parse(string $contents): ClassroomRosterFileData
    {
        if (str_starts_with($contents, self::UTF8_BOM)) {
            $contents = substr($contents, strlen(self::UTF8_BOM));
        }

        // UTF-16 text is valid UTF-8 byte for byte when it is ASCII, but full
        // of NUL bytes; no roster has one.
        if (! mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0")) {
            throw new ClassroomRosterInvalidException(ClassroomRosterInvalidReason::Encoding);
        }

        // The header is the first line itself: a file starting with a blank line has none.
        $lines = preg_split('/\r\n|\n|\r/', $contents, 2);
        [$delimiter, $columns] = $this->header($lines === false ? '' : $lines[0]);

        $stream = fopen('php://temp', 'r+b');

        if ($stream === false) {
            throw new RuntimeException('Cannot open a temporary stream for the CSV roster.');
        }

        try {
            fwrite($stream, $contents);
            rewind($stream);

            return new ClassroomRosterFileData($delimiter, $this->rows($stream, $delimiter, $columns));
        } finally {
            fclose($stream);
        }
    }

    /**
     * The separator and the position of each known column, from the first
     * line. The separator is the one that makes both `nama` and `email`
     * columns appear.
     *
     * @return array{0: ','|';', 1: array{name: int, email: int, student_number: int|null, width: int}}
     *
     * @throws ClassroomRosterInvalidException
     */
    private function header(string $line): array
    {
        foreach (self::DELIMITERS as $delimiter) {
            $cells = array_map(
                static fn (?string $cell): string => mb_strtolower(trim((string) $cell)),
                str_getcsv($line, $delimiter, self::ENCLOSURE, self::NO_ESCAPE),
            );

            $name = $this->columnOf($cells, self::NAME_COLUMNS);
            $email = $this->columnOf($cells, self::EMAIL_COLUMNS);

            if ($name !== null && $email !== null) {
                return [$delimiter, [
                    'name' => $name,
                    'email' => $email,
                    'student_number' => $this->columnOf($cells, self::STUDENT_NUMBER_COLUMNS),
                    'width' => count($cells),
                ]];
            }
        }

        throw new ClassroomRosterInvalidException(ClassroomRosterInvalidReason::Header);
    }

    /**
     * @param  resource  $stream
     * @param  array{name: int, email: int, student_number: int|null, width: int}  $columns
     * @return list<ClassroomRosterRowData>
     *
     * @throws ClassroomRosterInvalidException
     */
    private function rows($stream, string $delimiter, array $columns): array
    {
        // The header is row 1.
        fgetcsv($stream, null, $delimiter, self::ENCLOSURE, self::NO_ESCAPE);
        $line = 1;
        $rows = [];

        while (($record = fgetcsv($stream, null, $delimiter, self::ENCLOSURE, self::NO_ESCAPE)) !== false) {
            $line++;

            // A blank line keeps its row number, as in a spreadsheet, and is not a participant.
            if ($this->blank($record)) {
                continue;
            }

            if (count($rows) >= ClassroomRules::ROSTER_MAX_ROWS) {
                throw new ClassroomRosterInvalidException(ClassroomRosterInvalidReason::TooManyRows);
            }

            $cell = static fn (?int $index): string => $index === null ? '' : trim((string) ($record[$index] ?? ''));

            $rows[] = new ClassroomRosterRowData(
                line: $line,
                name: $cell($columns['name']),
                email: $cell($columns['email']),
                studentNumber: $cell($columns['student_number']),
                // More cells than the header has columns: usually a separator
                // inside an unquoted name, so the columns slid.
                malformed: count($record) > $columns['width'],
            );
        }

        if ($rows === []) {
            throw new ClassroomRosterInvalidException(ClassroomRosterInvalidReason::Empty);
        }

        return $rows;
    }

    /**
     * @param  list<string>  $cells
     * @param  list<string>  $names
     */
    private function columnOf(array $cells, array $names): ?int
    {
        foreach ($cells as $index => $cell) {
            if (in_array($cell, $names, true)) {
                return $index;
            }
        }

        return null;
    }

    /** @param array<int, string|null> $record */
    private function blank(array $record): bool
    {
        foreach ($record as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }
}
