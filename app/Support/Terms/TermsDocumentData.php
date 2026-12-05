<?php

namespace App\Support\Terms;

/**
 * The official Terms as the donor API serves them: a version naming the text, and its blocks.
 */
final class TermsDocumentData
{
    /**
     * @param  list<TermsBlock>  $blocks
     */
    public function __construct(
        public readonly string $version,
        public readonly array $blocks,
    ) {}
}
