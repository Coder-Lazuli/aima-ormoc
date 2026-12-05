<?php

namespace App\Support\Terms;

/**
 * One row of a table in the Terms; the first is the header.
 */
final class TermsRow
{
    /**
     * @param  list<TermsCell>  $cells
     */
    public function __construct(
        public readonly bool $header,
        public readonly array $cells,
    ) {}
}
