<?php

namespace App\Services\Search\Providers;

use App\Enums\BsfStaffRole;
use App\Filament\Facility\Resources\Accounts\FacilityAccountResource;
use App\Models\BsfStaffAccount;
use App\Models\Contact;
use App\Models\Profile;
use App\Services\Search\SearchGroup;
use App\Services\Search\SearchProvider;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchTerm;
use Illuminate\Database\Eloquent\Builder;

/**
 * R8.3, R1.18 (drafted, B168): the facility's own staff, by name and by their contacts (a phone number however written, an email), among
 * the people the Persons list lets this staff member reach. Donors are not found here, nor by a contact: a donor is looked for by name
 * only (DonorSearch). A result opens the person's page and says their role and, when a contact found them, which one.
 */
class StaffSearch implements SearchProvider
{
    public function label(): string
    {
        return 'Staff';
    }

    public function search(BsfStaffAccount $staff, SearchTerm $term, int $limit): ?SearchGroup
    {
        if (! FacilityAccountResource::canViewAny()) {
            return null;
        }

        $contact = $term->contact();

        $found = FacilityAccountResource::getEloquentQuery()
            ->reorder()
            ->whereHas('user.bsfStaffAccount', fn (Builder $accounts): Builder => $accounts->where('bsf_verified_id', $staff->bsf_verified_id))
            ->where(function (Builder $match) use ($term, $contact): void {
                $match->where(fn (Builder $named): Builder => $term->whereNamed($named, ['last_name', 'first_name', 'middle_name']));

                if ($contact !== null) {
                    $match->orWhereHas('user.contacts', fn (Builder $contacts): Builder => $contacts->where('kind', $contact['kind'])->where('contact', 'like', $contact['like']));
                }
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit($limit + 1)
            ->get();

        if ($found->isEmpty()) {
            return null;
        }

        return new SearchGroup(
            'staff',
            $this->label(),
            $found->take($limit)->map(fn (Profile $profile): SearchResult => new SearchResult(
                $profile->full_name,
                collect([
                    $profile->user?->bsfStaffAccount?->role === BsfStaffRole::Administrator->value ? 'Administrator' : 'Staff',
                    $contact === null ? null : $profile->user?->contacts->first(fn (Contact $held): bool => str_contains(mb_strtolower($held->contact), $contact['needle']))?->contact,
                ])->filter()->implode(' · '),
                FacilityAccountResource::getUrl('view', ['record' => $profile]),
            ))->values()->all(),
            $found->count() > $limit ? FacilityAccountResource::getUrl('index', ['search' => $term->raw]) : null,
        );
    }
}
