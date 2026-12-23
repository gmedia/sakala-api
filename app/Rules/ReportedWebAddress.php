<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Abuse\ReportedUrl;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** The address in an abuse report: http or https, as ReportedUrl reads it. */
final class ReportedWebAddress implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ReportedUrl::parse($value) === null) {
            $fail('Isi alamat web yang lengkap, misalnya https://nama.sakala.app/halaman.');
        }
    }
}
