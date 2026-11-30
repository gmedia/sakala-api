<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Classroom;

use App\Models\Classroom;
use App\Services\Learn\ClassroomRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

final class ClassroomRosterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $classroom = $this->route('classroom');

        return $classroom instanceof Classroom && $this->user()?->can('update', $classroom) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            /**
             * The CSV roster, `multipart/form-data`, at most 256 KB: UTF-8 (a BOM is fine), commas or semicolons, a
             * header row with `nama` (or `name`) and `email`, and optionally `nim` (or `npm`, `nomor`); other columns
             * are ignored. At most 200 rows.
             */
            'file' => ['required', 'file', 'max:'.ClassroomRules::ROSTER_MAX_KILOBYTES],
        ];
    }

    public function contents(): string
    {
        /** @var UploadedFile $file */
        $file = $this->file('file');

        return (string) $file->get();
    }
}
