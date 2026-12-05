<?php

namespace App\Support\Terms;

/**
 * One cell of a table in the Terms.
 */
final class TermsCell
{
    /**
     * @param  list<TermsSpan>  $spans
     */
    public function __construct(public readonly array $spans) {}
}
