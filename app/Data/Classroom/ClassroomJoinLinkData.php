<?php

declare(strict_types=1);

namespace App\Data\Classroom;

use Carbon\CarbonImmutable;

/** A new class link: the token exists only here, the class keeps its hash. */
final readonly class ClassroomJoinLinkData
{
    public function __construct(
        public string $classroom_id,
        public string $token,
        public CarbonImmutable $expires_at,
    ) {}
}
