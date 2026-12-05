<?php

namespace App\Services\Search;

/**
 * R8.3 (drafted, B168): the matches of one kind, as many as the dropdown shows, and, when there are more, the list that holds them
 * all with the search filled in.
 */
final class SearchGroup
{
    /**
     * @param  list<SearchResult>  $results
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly array $results,
        public readonly ?string $seeAllUrl = null,
    ) {}

    /** @return array{key: string, label: string, results: list<array{title: string, subtitle: string, url: string}>, see_all: ?string} */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'results' => array_map(fn (SearchResult $result): array => $result->toArray(), $this->results),
            'see_all' => $this->seeAllUrl,
        ];
    }
}
