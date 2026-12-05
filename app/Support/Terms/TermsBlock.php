<?php

namespace App\Support\Terms;

/**
 * One block of the Terms, flat so any client can draw it without recursion: a heading, a paragraph, one item of a list
 * (with its depth), a quotation, a rule, or a table.
 */
final class TermsBlock
{
    /**
     * @param  string  $type  `heading`, `paragraph`, `list_item`, `quote`, `rule` or `table`
     * @param  int  $level  a heading's level (1 to 6), a list item's depth (0 is the top), otherwise 0
     * @param  bool  $ordered  a list item belongs to a numbered list
     * @param  int|null  $number  a numbered list item's number
     * @param  list<TermsSpan>  $spans  the text of a heading, paragraph, list item or quotation
     * @param  list<TermsRow>  $rows  a table's rows
     * @param  string|null  $anchor  a heading's id on the web page (the target of a `#section` link), otherwise null
     */
    public function __construct(
        public readonly string $type,
        public readonly int $level = 0,
        public readonly bool $ordered = false,
        public readonly ?int $number = null,
        public readonly array $spans = [],
        public readonly array $rows = [],
        public readonly ?string $anchor = null,
    ) {}
}
