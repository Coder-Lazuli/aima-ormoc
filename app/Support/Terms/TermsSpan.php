<?php

namespace App\Support\Terms;

/**
 * A run of text inside the Terms with one style: plain, bold, italic, or a link.
 */
final class TermsSpan
{
    public function __construct(
        public readonly string $text,
        public readonly bool $bold = false,
        public readonly bool $italic = false,
        public readonly ?string $href = null,
    ) {}
}
