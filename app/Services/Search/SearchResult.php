<?php

namespace App\Services\Search;

/** R8.3 (drafted, B168): one thing a search found, as the dropdown shows it: what it is, a line to tell it from another, and the page it opens. */
final class SearchResult
{
    public function __construct(
        public readonly string $title,
        public readonly string $subtitle,
        public readonly string $url,
    ) {}

    /** @return array{title: string, subtitle: string, url: string} */
    public function toArray(): array
    {
        return ['title' => $this->title, 'subtitle' => $this->subtitle, 'url' => $this->url];
    }
}
