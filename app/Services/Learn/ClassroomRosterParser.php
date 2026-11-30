<?php

declare(strict_types=1);

namespace App\Services\Learn;

use App\Data\Classroom\ClassroomRosterFileData;
use App\Data\Classroom\ClassroomRosterRowData;
use App\Enums\ClassroomRosterInvalidReason;
use App\Exceptions\Classroom\ClassroomRosterInvalidException;
use League\Csv\Exception as CsvException;
use League\Csv\Reader;

/**
 * Reads a CSV roster (ADR-026, design section 5) with league/csv: UTF-8 with
 * or without a BOM, separated by commas or by semicolons (what Excel with an
 * Indonesian locale saves), a header row naming the columns, at most
 * ClassroomRules::ROSTER_MAX_ROWS data rows.
 *
 * The library reads the records (RFC 4180 quoting, quoted separators and
 * line breaks, CRLF), skips the input BOM, skips blank lines while keeping
 * each record's offset, and maps the columns through an offset header. What
 * stays here is Sakala's: refusing anything but UTF-8, picking the separator
 * from the header row (the one that shows both `nama` and `email`, tried in
 * a fixed order, so the same file always reads the same way), the accepted
 * column names, the row limit, and the row numbers a spreadsheet shows.
 * Unknown columns are ignored, since campus exports carry many.
 */
final class ClassroomRosterParser
{
    public const DELIMITERS = [',', ';'];

    /** Header names, compared lower-cased and trimmed. */
    public const NAME_COLUMNS = ['nama', 'name'];

    public const EMAIL_COLUMNS = ['email', 'e-mail'];

    public const STUDENT_NUMBER_COLUMNS = ['nim', 'npm', 'nomor'];

    /** RFC 4180 has no escape character; a doubled quote is the escape. */
    private const NO_ESCAPE = '';

    /** The header row is the first record: offset 0. */
    private const HEADER_OFFSET = 0;

    /** Key of the cell just past the header's last column; anything there means the row has more cells than the header. */
    private const OVERFLOW = 'overflow';

    /**
     * @throws ClassroomRosterInvalidException
     */
    public function parse(string $contents): ClassroomRosterFileData
    {
        // UTF-16 text is valid UTF-8 byte for byte when it is ASCII, but full
        // of NUL bytes; no roster has one. A UTF-8 BOM is skipped by the reader.
        if (! mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0")) {
            throw new ClassroomRosterInvalidException(ClassroomRosterInvalidReason::Encoding);
        }

        try {
            $reader = Reader::fromString($contents)->setEscape(self::NO_ESCAPE);
            [$delimiter, $columns] = $this->header($reader);

            return new ClassroomRosterFileData($delimiter, $this->rows($reader->setDelimiter($delimiter), $columns));
        } catch (CsvException) {
            // Only a header the library cannot read reaches here.
            throw new ClassroomRosterInvalidException(ClassroomRosterInvalidReason::Header);
        }
    }

    /**
     * The separator, and the header map league/csv combines each record
     * with: column offset => `name`, `email`, `student_number`, plus
     * OVERFLOW at the offset right after the header's last column.
     *
     * @param  Reader<array<array-key, string|null>>  $reader
     * @return array{0: ','|';', 1: array<int, string>}
     *
     * @throws ClassroomRosterInvalidException
     * @throws CsvException
     */
    private function header(Reader $reader): array
    {
        foreach (self::DELIMITERS as $delimiter) {
            $cells = $this->headerCells($reader->setDelimiter($delimiter));

            if ($cells === null) {
                break;
            }

            $name = $this->columnOf($cells, self::NAME_COLUMNS);
            $email = $this->columnOf($cells, self::EMAIL_COLUMNS);

            if ($name !== null && $email !== null) {
                $map = [$name => 'name', $email => 'email', count($cells) => self::OVERFLOW];
                $number = $this->columnOf($cells, self::STUDENT_NUMBER_COLUMNS);

                if ($number !== null) {
                    $map[$number] = 'student_number';
                }

                ksort($map);

                return [$delimiter, $map];
            }
        }

        throw new ClassroomRosterInvalidException(ClassroomRosterInvalidReason::Header);
    }

    /**
     * The first record, lower-cased and trimmed, or null when the first line
     * is blank: the header must be the very first line. league/csv skips
     * blank records but keeps their offsets, so the first record it gives
     * has offset 0 only when the file starts with it.
     *
     * @param  Reader<array<array-key, string|null>>  $reader
     * @return list<string>|null
     *
     * @throws CsvException
     */
    private function headerCells(Reader $reader): ?array
    {
        foreach ($reader->getRecords() as $offset => $record) {
            if ($offset !== self::HEADER_OFFSET) {
                return null;
            }

            return array_map(static fn (?string $cell): string => mb_strtolower(trim((string) $cell)), array_values($record));
        }

        return null;
    }

    /**
     * @param  Reader<array<array-key, string|null>>  $reader
     * @param  array<int, string>  $columns
     * @return list<ClassroomRosterRowData>
     *
     * @throws ClassroomRosterInvalidException
     * @throws CsvException
     */
    private function rows(Reader $reader, array $columns): array
    {
        $rows = [];

        foreach ($reader->getRecords($columns) as $offset => $record) {
            if ($offset === self::HEADER_OFFSET) {
                continue;
            }

            $cell = static fn (string $key): string => trim((string) ($record[$key] ?? ''));
            $name = $cell('name');
            $email = $cell('email');
            $studentNumber = $cell('student_number');
            $malformed = $record[self::OVERFLOW] !== null;

            // A row of separators only, like a blank line, is not a participant.
            if (! $malformed && $name === '' && $email === '' && $studentNumber === '') {
                continue;
            }

            if (count($rows) >= ClassroomRules::ROSTER_MAX_ROWS) {
                throw new ClassroomRosterInvalidException(ClassroomRosterInvalidReason::TooManyRows);
            }

            $rows[] = new ClassroomRosterRowData(
                // The row number a spreadsheet shows: the header is row 1.
                line: $offset + 1,
                name: $name,
                email: $email,
                studentNumber: $studentNumber,
                // More cells than the header has columns: usually a separator
                // inside an unquoted name, so the columns slid.
                malformed: $malformed,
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
}
