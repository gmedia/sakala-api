<?php

declare(strict_types=1);

namespace App\Data\System;

use App\Enums\PlatformCheckStatus;

/** One check of `platform:health`: its status and the fields behind it. */
final readonly class PlatformCheckData
{
    /** @param  array<string, mixed>  $details  JSON-ready, never an email, IP address, token, or exception text; empty when the check could not run. */
    public function __construct(
        public PlatformCheckStatus $status,
        public array $details = [],
    ) {}

    /** @param  array<string, mixed>  $details */
    public static function found(bool $problem, array $details): self
    {
        return new self($problem ? PlatformCheckStatus::Problem : PlatformCheckStatus::Ok, $details);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['status' => $this->status->value, ...$this->details];
    }
}
