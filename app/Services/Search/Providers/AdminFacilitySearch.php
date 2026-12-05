<?php

namespace App\Services\Search\Providers;

use App\Filament\Resources\BloodServiceFacilities\Decommissioned\BsfDecommissionedResource;
use App\Filament\Resources\BloodServiceFacilities\Unverified\UnverifiedFacilityResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Models\BsfContact;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\User;
use App\Services\Search\AdminSearchProvider;
use App\Services\Search\SearchGroup;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchTerm;
use Illuminate\Database\Eloquent\Builder;

/**
 * R8.3, R3.1, R3.7 (drafted, B168): the facilities, by name, and a verified one by its public contacts too. Verified facilities (of any
 * state but decommissioned), decommissioned ones and unverified ones are each the set of the list that holds them, and a result opens
 * that facility's own page. A result says what the facility is and, when a contact found it, which one.
 */
class AdminFacilitySearch implements AdminSearchProvider
{
    public function label(): string
    {
        return 'Facilities';
    }

    public function search(User $admin, SearchTerm $term, int $limit): ?SearchGroup
    {
        $results = collect();

        if (BsfVerifiedResource::canViewAny()) {
            $results = $results->concat($this->verified($term, $limit));
        }

        if (BsfDecommissionedResource::canViewAny()) {
            $results = $results->concat($this->decommissioned($term, $limit));
        }

        if (UnverifiedFacilityResource::canViewAny()) {
            $results = $results->concat($this->unverified($term, $limit));
        }

        return $results->isEmpty() ? null : new SearchGroup('facilities', $this->label(), $results->take($limit)->values()->all());
    }

    /** @return list<SearchResult> */
    private function verified(SearchTerm $term, int $limit): array
    {
        $contact = $term->contact();

        return BsfVerifiedResource::getEloquentQuery()
            ->reorder()
            ->with('contacts')
            ->where(function (Builder $match) use ($term, $contact): void {
                $match->where(fn (Builder $named): Builder => $this->named($named, $term));

                if ($contact !== null) {
                    $match->orWhereHas('contacts', fn (Builder $contacts): Builder => $contacts->where('kind', $contact['kind'])->where('contact', 'like', $contact['like']));
                }
            })
            ->orderBy('display_name')
            ->limit($limit)
            ->get()
            ->map(fn (BsfVerified $facility): SearchResult => new SearchResult(
                $facility->getFilamentName(),
                collect([
                    $facility->kind->getLabel(),
                    $facility->status->getLabel(),
                    $contact === null ? null : $facility->contacts->first(fn (BsfContact $held): bool => str_contains(mb_strtolower($held->contact), $contact['needle']))?->contact,
                ])->filter()->implode(' · '),
                BsfVerifiedResource::getUrl('view', ['record' => $facility]),
            ))
            ->all();
    }

    /** @return list<SearchResult> */
    private function decommissioned(SearchTerm $term, int $limit): array
    {
        return BsfDecommissionedResource::getEloquentQuery()
            ->reorder()
            ->where(fn (Builder $named): Builder => $this->named($named, $term))
            ->orderBy('display_name')
            ->limit($limit)
            ->get()
            ->map(fn (BsfVerified $facility): SearchResult => new SearchResult(
                $facility->getFilamentName(),
                'Decommissioned',
                BsfDecommissionedResource::getUrl('view', ['record' => $facility]),
            ))
            ->all();
    }

    /** @return list<SearchResult> */
    private function unverified(SearchTerm $term, int $limit): array
    {
        return UnverifiedFacilityResource::getEloquentQuery()
            ->reorder()
            ->where(function (Builder $named) use ($term): void {
                foreach ($term->words as $word) {
                    $named->where('display_name', 'like', $term->contains($word));
                }
            })
            ->orderBy('display_name')
            ->limit($limit)
            ->get()
            ->map(fn (BsfUnverified $facility): SearchResult => new SearchResult(
                (string) $facility->display_name,
                'Unverified facility',
                UnverifiedFacilityResource::getUrl('edit', ['record' => $facility]),
            ))
            ->all();
    }

    /** A facility with every word typed in its name. */
    private function named(Builder $query, SearchTerm $term): Builder
    {
        foreach ($term->words as $word) {
            $query->where(fn (Builder $any): Builder => $any
                ->where('display_name', 'like', $term->contains($word))
                ->orWhereHas('bsf', fn (Builder $bsf): Builder => $bsf->where('full_name', 'like', $term->contains($word))));
        }

        return $query;
    }
}
