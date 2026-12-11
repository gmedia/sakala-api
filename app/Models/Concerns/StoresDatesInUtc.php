<?php

declare(strict_types=1);

namespace App\Models\Concerns;

/**
 * Writes date attributes as UTC. Eloquent formats a date with its own
 * timezone and drops the offset, so `10:00+07:00` would be stored as
 * `10:00` and read back as `10:00Z`, seven hours late. For models whose
 * times come from clients (ADR-026 class end and deadlines).
 */
trait StoresDatesInUtc
{
    /**
     * Unlike Eloquent's own, which passes an empty value through as it is,
     * an empty value becomes null: `''` is never a valid timestamp.
     *
     * @param  mixed  $value
     * @return string|null
     */
    public function fromDateTime($value)
    {
        if (empty($value)) {
            return null;
        }

        return $this->asDateTime($value)->utc()->format($this->getDateFormat());
    }
}
