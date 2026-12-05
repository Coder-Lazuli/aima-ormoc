<?php

use App\Support\Terms\TermsBlock;
use App\Support\Terms\TermsDocumentBlocks;
use App\Support\Terms\TermsSpan;

const TERMS_SAMPLE = <<<'MD'
# Title

Intro with **bold**, *soft* and a [link](https://example.test/page).

- one
  - nested
- two

1. first
2. second

> quoted words

---

| A | B |
|---|---|
| 1 | **2** |

<!-- hidden draft note -->

<script>alert(1)</script>

End
MD;

/** @return list<TermsBlock> */
function termsSampleBlocks(): array
{
    return TermsDocumentBlocks::fromMarkdown(TERMS_SAMPLE);
}

function termsSpanText(TermsBlock $block): string
{
    return implode('', array_map(fn (TermsSpan $span): string => $span->text, $block->spans));
}

it('turns the Terms into the blocks the app draws, in the document\'s own order (R1.15)', function (): void {
    $blocks = termsSampleBlocks();

    expect(array_map(fn (TermsBlock $b): string => $b->type, $blocks))->toBe([
        'heading', 'paragraph',
        'list_item', 'list_item', 'list_item',
        'list_item', 'list_item',
        'quote', 'rule', 'table', 'paragraph',
    ]);
    expect(termsSpanText($blocks[0]))->toBe('Title')
        ->and($blocks[0]->level)->toBe(1);
});

it('keeps bold, italic and links, so the app can show them (R1.15)', function (): void {
    $spans = termsSampleBlocks()[1]->spans;
    $byText = collect($spans)->keyBy(fn (TermsSpan $s): string => $s->text);

    expect($byText['bold']->bold)->toBeTrue()
        ->and($byText['soft']->italic)->toBeTrue()
        ->and($byText['link']->href)->toBe('https://example.test/page')
        ->and($byText['Intro with ']->bold)->toBeFalse();
});

it('keeps list depth and the numbers of an ordered list (R1.15)', function (): void {
    $items = array_values(array_filter(termsSampleBlocks(), fn (TermsBlock $b): bool => $b->type === 'list_item'));

    expect(array_map(fn (TermsBlock $b): int => $b->level, $items))->toBe([0, 1, 0, 0, 0])
        ->and(array_map(fn (TermsBlock $b): bool => $b->ordered, $items))->toBe([false, false, false, true, true])
        ->and([$items[3]->number, $items[4]->number])->toBe([1, 2]);
});

it('keeps a table\'s header and its cells (R1.15)', function (): void {
    $table = collect(termsSampleBlocks())->firstWhere('type', 'table');

    expect($table->rows)->toHaveCount(2)
        ->and($table->rows[0]->header)->toBeTrue()
        ->and($table->rows[1]->header)->toBeFalse()
        ->and($table->rows[1]->cells[1]->spans[0]->bold)->toBeTrue()
        ->and($table->rows[1]->cells[1]->spans[0]->text)->toBe('2');
});

it('drops raw HTML and the document\'s draft comment, so they never reach the app (R1.15)', function (): void {
    $all = json_encode(termsSampleBlocks());

    expect($all)->not->toContain('hidden draft note')
        ->and($all)->not->toContain('alert(1)')
        ->and($all)->not->toContain('<script');
});

it('names the version of the text, so a changed Terms can be told from the one accepted (R1.15)', function (): void {
    expect(TermsDocumentBlocks::versionOf('One'))->toBe(TermsDocumentBlocks::versionOf('One'))
        ->and(TermsDocumentBlocks::versionOf('One'))->not->toBe(TermsDocumentBlocks::versionOf('Two'));
});
