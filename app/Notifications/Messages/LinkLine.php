<?php

declare(strict_types=1);

namespace App\Notifications\Messages;

use Illuminate\Contracts\Support\Htmlable;
use Stringable;

/**
 * A paragraph that ends in the address of a page, for a mail with more links
 * than its one button. The shared template renders the address with the
 * mail::link component: a link in the HTML part, the plain address in the
 * text part.
 */
final readonly class LinkLine implements Htmlable, Stringable
{
    public function __construct(
        public string $before,
        public string $url,
    ) {}

    /** The whole sentence as plain text, for anything that reads the lines as text. */
    public function __toString(): string
    {
        return $this->before.$this->url;
    }

    /** The whole sentence, escaped, for anything that renders lines without the shared template. */
    public function toHtml(): string
    {
        return e((string) $this);
    }
}
