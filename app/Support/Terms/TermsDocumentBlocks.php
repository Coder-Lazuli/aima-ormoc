<?php

namespace App\Support\Terms;

use App\Support\TermsDocument;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\Table\TableRow;
use League\CommonMark\Extension\Table\TableSection;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;

/**
 * R1.15: the official Terms (`docs/official/terms-and-conditions.md`, the one source of the wording) as flat blocks, so
 * the mobile app shows the same document the web does, in the same order, without a Markdown engine of its own.
 *
 * Raw HTML in the source, including the draft checklist comment at the top of the file, is dropped rather than passed
 * on, as `TermsDocument::html()` does for the web.
 */
final class TermsDocumentBlocks
{
    /**
     * The current Terms, read from the document.
     */
    public static function current(): TermsDocumentData
    {
        $markdown = TermsDocument::markdown();

        return new TermsDocumentData(self::versionOf($markdown), self::fromMarkdown($markdown));
    }

    /**
     * A short name for this exact text, so a later change to the Terms can be told from the one a donor accepted.
     */
    public static function versionOf(string $markdown): string
    {
        return substr(hash('sha256', $markdown), 0, 12);
    }

    /**
     * @return list<TermsBlock>
     */
    public static function fromMarkdown(string $markdown): array
    {
        $environment = new Environment(['html_input' => 'strip', 'allow_unsafe_links' => false]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new TableExtension);

        $blocks = [];
        self::walk((new MarkdownParser($environment))->parse($markdown), $blocks);

        return $blocks;
    }

    /**
     * @param  list<TermsBlock>  $blocks
     */
    private static function walk(Node $parent, array &$blocks): void
    {
        foreach ($parent->children() as $node) {
            if ($node instanceof Heading) {
                $spans = self::inlines($node);
                $blocks[] = new TermsBlock(
                    'heading',
                    level: $node->getLevel(),
                    spans: $spans,
                    // The id the web page gives this heading, so a link can land on the same section in the app (D26).
                    anchor: TermsDocument::slug(implode('', array_map(fn (TermsSpan $span): string => $span->text, $spans))),
                );
            } elseif ($node instanceof Paragraph) {
                $blocks[] = new TermsBlock('paragraph', spans: self::inlines($node));
            } elseif ($node instanceof ListBlock) {
                self::list($node, 0, $blocks);
            } elseif ($node instanceof BlockQuote) {
                foreach ($node->children() as $child) {
                    if ($child instanceof Paragraph) {
                        $blocks[] = new TermsBlock('quote', spans: self::inlines($child));
                    }
                }
            } elseif ($node instanceof ThematicBreak) {
                $blocks[] = new TermsBlock('rule');
            } elseif ($node instanceof Table) {
                $blocks[] = new TermsBlock('table', rows: self::rows($node));
            }
            // Anything else (raw HTML blocks, the draft comment) is dropped.
        }
    }

    /**
     * @param  list<TermsBlock>  $blocks
     */
    private static function list(ListBlock $list, int $depth, array &$blocks): void
    {
        $data = $list->getListData();
        $ordered = $data->type === ListBlock::TYPE_ORDERED;
        $number = $data->start ?? 1;

        foreach ($list->children() as $item) {
            if (! $item instanceof ListItem) {
                continue;
            }

            $first = true;
            foreach ($item->children() as $child) {
                if ($child instanceof Paragraph) {
                    $blocks[] = $first
                        ? new TermsBlock('list_item', level: $depth, ordered: $ordered, number: $ordered ? $number : null, spans: self::inlines($child))
                        : new TermsBlock('paragraph', spans: self::inlines($child));
                    $first = false;
                } elseif ($child instanceof ListBlock) {
                    self::list($child, $depth + 1, $blocks);
                }
            }

            $number++;
        }
    }

    /**
     * @return list<TermsRow>
     */
    private static function rows(Table $table): array
    {
        $rows = [];

        foreach ($table->children() as $section) {
            if (! $section instanceof TableSection) {
                continue;
            }

            foreach ($section->children() as $row) {
                if (! $row instanceof TableRow) {
                    continue;
                }

                $cells = [];
                foreach ($row->children() as $cell) {
                    if ($cell instanceof TableCell) {
                        $cells[] = new TermsCell(self::inlines($cell));
                    }
                }

                $rows[] = new TermsRow($section->isHead(), $cells);
            }
        }

        return $rows;
    }

    /**
     * @return list<TermsSpan>
     */
    private static function inlines(Node $parent, bool $bold = false, bool $italic = false, ?string $href = null): array
    {
        $spans = [];

        foreach ($parent->children() as $node) {
            if ($node instanceof Text) {
                $spans[] = new TermsSpan($node->getLiteral(), $bold, $italic, $href);
            } elseif ($node instanceof Code) {
                $spans[] = new TermsSpan($node->getLiteral(), $bold, $italic, $href);
            } elseif ($node instanceof Newline) {
                $spans[] = new TermsSpan($node->getType() === Newline::HARDBREAK ? "\n" : ' ', $bold, $italic, $href);
            } elseif ($node instanceof Strong) {
                array_push($spans, ...self::inlines($node, true, $italic, $href));
            } elseif ($node instanceof Emphasis) {
                array_push($spans, ...self::inlines($node, $bold, true, $href));
            } elseif ($node instanceof Link) {
                array_push($spans, ...self::inlines($node, $bold, $italic, self::safeHref($node->getUrl())));
            }
            // Raw inline HTML and images are dropped.
        }

        return self::merged($spans);
    }

    /**
     * Only links a reader can follow safely: web and mail addresses, and the document's own `#section` anchors.
     */
    private static function safeHref(string $url): ?string
    {
        return preg_match('/^(https?:\/\/|mailto:|tel:|#)/i', $url) === 1 ? $url : null;
    }

    /**
     * Joins neighbouring spans that look the same.
     *
     * @param  list<TermsSpan>  $spans
     * @return list<TermsSpan>
     */
    private static function merged(array $spans): array
    {
        $merged = [];

        foreach ($spans as $span) {
            $last = end($merged);

            if ($last instanceof TermsSpan
                && $last->bold === $span->bold
                && $last->italic === $span->italic
                && $last->href === $span->href) {
                $merged[count($merged) - 1] = new TermsSpan($last->text.$span->text, $span->bold, $span->italic, $span->href);

                continue;
            }

            $merged[] = $span;
        }

        return $merged;
    }
}
