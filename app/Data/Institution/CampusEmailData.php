<?php

declare(strict_types=1);

namespace App\Data\Institution;

/** An accepted campus address (CampusEmailMatcher). */
final readonly class CampusEmailData
{
    public function __construct(
        /** Normalized: trimmed, lowercase, host in ASCII. */
        public string $email,
        /** Local part without `+tag`, then `@host`: one mailbox, one claim. */
        public string $canonical,
        public string $host,
        /** Registrable domain under the allowed suffix: the institution key. */
        public string $institutionDomain,
    ) {}
}
