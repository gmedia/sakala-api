<?php

declare(strict_types=1);

namespace App\Data\Deployment;

/**
 * Which runtime lines of one report fit the project's daily budget
 * (RuntimeLogBudget::admit()), in the order they were given.
 */
final readonly class RuntimeLogAdmissionData
{
    /**
     * @param  list<bool>  $admitted  One entry per line: true to store it, false to acknowledge and drop it.
     * @param  bool  $noticeDue  Whether this report reached the budget first today, so the notice line is stored now.
     */
    public function __construct(
        public array $admitted,
        public bool $noticeDue,
    ) {}
}
