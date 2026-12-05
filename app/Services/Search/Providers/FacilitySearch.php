<?php

namespace App\Services\Search\Providers;

use App\Enums\BsfStatus;
use App\Filament\Facility\Pages\NetworkStock;
use App\Filament\Facility\Pages\Tenancy\EditFacilityProfile;
use App\Filament\Facility\Resources\Unverified\FacilityUnverifiedResource;
use App\Models\BsfContact;
use App\Models\BsfStaffAccount;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Services\Search\SearchGroup;
use App\Services\Search\SearchProvider;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchTerm;
use Illuminate\Database\Eloquent\Builder;

/**
 * R8.3, R3.7, R7.4 (drafted, B168): facilities, by name and by their public contacts (R3.7: a facility's phone and email are shown to the
 * network). Another active verified facility opens on Network Stock with its details window open, and the facility's own opens its
 * profile. Unverified facilities (R5.2), the list's own set, are found by name and open that list. Suspended and decommissioned
 * facilities have nothing to offer and are left out, as Network Stock leaves them out.
 */
class FacilitySearch implements SearchProvider
{
    public function label(): string
    {
        return 'Facilities';
    }

    public function search(BsfStaffAccount $staff, SearchTerm $term, int $limit): ?SearchGroup
    {
        $results = collect();

        if (NetworkStock::canAccess()) {
            $results = $results->concat($this->verified($staff, $term, $limit));
        }

        if (FacilityUnverifiedResource::canViewAny()) {
            $results = $results->concat($this->unverified($term, $limit));
        }

        return $results->isEmpty() ? null : new SearchGroup('facilities', $this->label(), $results->take($limit)->values()->all());
    }

    /** @return list<SearchResult> */
    private function verified(BsfStaffAccount $staff, SearchTerm $term, int $limit): array
    {
        $contact = $term->contact();

        return BsfVerified::query()
            ->where('status', BsfStatus::Active->value)
            ->with(['bsf', 'contacts'])
            ->where(function (Builder $match) use ($term, $contact): void {
                $match->where(function (Builder $named) use ($term): void {
                    foreach ($term->words as $word) {
                        $named->where(fn (Builder $any): Builder => $any
                            ->where('display_name', 'like', $term->contains($word))
                            ->orWhereHas('bsf', fn (Builder $bsf): Builder => $bsf->where('full_name', 'like', $term->contains($word))));
                    }
                });

                if ($contact !== null) {
                    $match->orWhereHas('contacts', fn (Builder $contacts): Builder => $contacts->where('kind', $contact['kind'])->where('contact', 'like', $contact['like']));
                }
            })
            ->orderBy('display_name')
            ->limit($limit)
            ->get()
            ->map(function (BsfVerified $facility) use ($staff, $contact): SearchResult {
                $own = (int) $facility->getKey() === (int) $staff->bsf_verified_id;

                return new SearchResult(
                    $facility->getFilamentName(),
                    collect([$facility->kind->getLabel(), $contact === null ? null : $this->matchedContact($facility, $contact['needle'])])->filter()->implode(' · '),
                    $own ? EditFacilityProfile::getUrl() : NetworkStock::getUrl(['facility' => $facility->getKey()]),
                );
            })
            ->all();
    }

    /** The facility's contact the search matched, so the result says why it is there. */
    private function matchedContact(BsfVerified $facility, string $needle): ?string
    {
        return $facility->contacts->first(fn (BsfContact $contact): bool => str_contains(mb_strtolower($contact->contact), $needle))?->contact;
    }

    /** @return list<SearchResult> */
    private function unverified(SearchTerm $term, int $limit): array
    {
        // The list's own set: every unverified facility not yet promoted, which every facility's staff may see.
        return FacilityUnverifiedResource::getEloquentQuery()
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
                FacilityUnverifiedResource::getUrl('index', ['search' => $term->raw]),
            ))
            ->all();
    }
}
