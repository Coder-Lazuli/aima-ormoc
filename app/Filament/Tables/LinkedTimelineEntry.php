<?php

namespace App\Filament\Tables;

use Closure;
use Devletes\FilamentTimelineView\Tables\Columns\TimelineEntry;

/**
 * B62: a timeline card that can carry links. The package escapes a card's text, so a reference in it can only be plain;
 * this adds one line of links (or plain names, for a reference the viewer may not open) above the card's footer, and
 * leaves the rest of the card to the package.
 */
class LinkedTimelineEntry extends TimelineEntry
{
    /** The package's footer, where the links are put in front. */
    private const FOOTER = '<div class="ftv-card-meta">';

    protected ?Closure $linksField = null;

    /**
     * @param  Closure(mixed): list<array{label: string, url: string|null}>  $links
     */
    public function links(Closure $links): static
    {
        $this->linksField = $links;

        return $this;
    }

    public function toEmbeddedHtml(): string
    {
        $html = parent::toEmbeddedHtml();
        $links = $this->linksField === null ? [] : ($this->linksField)($this->getRecord());

        if ($links === []) {
            return $html;
        }

        $line = '<p class="ftv-card-content ftv-card-links">'.collect($links)
            ->map(fn (array $link): string => $link['url'] === null
                ? e($link['label'])
                : '<a href="'.e($link['url']).'" style="color: var(--primary-600); font-weight: 500; text-decoration: underline;">'.e($link['label']).'</a>')
            ->implode('<br>').'</p>';

        // A card with a footer takes the line before it; one with none (no author, no time) takes it last.
        return str_contains($html, self::FOOTER)
            ? str_replace(self::FOOTER, $line.self::FOOTER, $html)
            : (string) preg_replace('~(</div>\s*</div>\s*)$~', $line.'$1', $html);
    }
}
