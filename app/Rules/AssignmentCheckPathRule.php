<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Learn\AssignmentCheckPath;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** An assignment check path that stays on the project's own host (AssignmentCheckPath). */
final class AssignmentCheckPathRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! AssignmentCheckPath::isValid($value)) {
            $fail('Path cek harus diawali satu garis miring (/), paling panjang '.AssignmentCheckPath::MAX_LENGTH.' karakter, tanpa domain, query string (?), fragmen (#), @, \\, spasi, atau segmen . dan .., juga dalam bentuk ter-encode.');
        }
    }
}
