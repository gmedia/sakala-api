<?php

declare(strict_types=1);

namespace App\Data\Classroom;

use App\Models\Classroom;
use Carbon\CarbonImmutable;

/**
 * A class as anyone holding its link or an invitation to it sees it, before
 * signing in.
 */
final readonly class ClassroomInviteData
{
    /** The token is a class link. */
    public const KIND_LINK = 'link';

    /** The token came in an invitation email from a CSV roster. */
    public const KIND_INVITATION = 'invitation';

    /**
     * @param  list<string>  $teacherNames
     * @param  self::KIND_*  $kind
     * @param  bool|null  $studentNumberProvided  Whether the invitation carries a student number from the CSV; null
     *                                            for a class link. Never the number itself.
     */
    public function __construct(
        public Classroom $classroom,
        public string $hostName,
        public array $teacherNames,
        public string $kind,
        public CarbonImmutable $expiresAt,
        public ?bool $studentNumberProvided,
    ) {}
}
