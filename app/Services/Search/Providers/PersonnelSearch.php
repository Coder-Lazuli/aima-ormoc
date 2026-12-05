<?php

namespace App\Services\Search\Providers;

use App\Models\BsfStaffAccount;
use App\Models\FacilityPersonnel;
use App\Services\Search\SearchGroup;
use App\Services\Search\SearchProvider;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchTerm;
use Filament\Resources\Resource;

/**
 * R8.3, R3.8 (drafted, B168): one of the facility's two lists of people (Physicians or Other Personnel), by name, for its administrators
 * only, by that list's own set. A blocked person is found and marked.
 */
abstract class PersonnelSearch implements SearchProvider
{
    /** @return class-string<resource> the list's resource */
    abstract protected function resource(): string;

    abstract protected function key(): string;

    abstract protected function kindLabel(): string;

    public function search(BsfStaffAccount $staff, SearchTerm $term, int $limit): ?SearchGroup
    {
        $resource = $this->resource();

        if (! $resource::canViewAny()) {
            return null;
        }

        $found = $term->whereNamed($resource::getEloquentQuery()->reorder(), ['name'])
            ->orderBy('name')
            ->limit($limit + 1)
            ->get();

        if ($found->isEmpty()) {
            return null;
        }

        return new SearchGroup(
            $this->key(),
            $this->label(),
            $found->take($limit)->map(fn (FacilityPersonnel $person): SearchResult => new SearchResult(
                $person->name,
                $person->isBlocked() ? $this->kindLabel().' · Blocked' : $this->kindLabel(),
                $resource::getUrl('view', ['record' => $person]),
            ))->values()->all(),
            $found->count() > $limit ? $resource::getUrl('index', ['search' => $term->raw]) : null,
        );
    }
}
