<?php

declare(strict_types=1);

namespace App\Exceptions\GitHub;

use App\Enums\RepositoryUrlError;
use Illuminate\Contracts\Debug\ShouldntReport;
use InvalidArgumentException;

/** The input names no GitHub repository. Callers turn it into a 422 field error. */
final class InvalidRepositoryUrlException extends InvalidArgumentException implements ShouldntReport
{
    public function __construct(
        public readonly RepositoryUrlError $reason,
    ) {
        parent::__construct($reason->message());
    }
}
