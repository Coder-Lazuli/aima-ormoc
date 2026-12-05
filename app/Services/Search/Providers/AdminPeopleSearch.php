<?php

namespace App\Services\Search\Providers;

use App\Filament\Resources\Users\Accounts\AccountResource;
use App\Models\Contact;
use App\Models\Profile;
use App\Models\User;
use App\Services\Search\AdminSearchProvider;
use App\Services\Search\SearchGroup;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchTerm;
use App\Support\AccountPresenter;
use Illuminate\Database\Eloquent\Builder;

/**
 * R8.3, R1.18 (drafted, B168): the people who hold an account, by name, and, when they hold an app administrator or facility staff
 * access, by their contacts too (a phone number however it is written, an email). A person who holds only donor access is found by
 * name only, as a donor is on the facility panel. The set is the Accounts list's own, so an administrator finds only the people the
 * list lets them reach. A result says the accesses the person holds and, when a contact found them, which one.
 */
class AdminPeopleSearch implements AdminSearchProvider
{
    public function label(): string
    {
        return 'People';
    }

    public function search(User $admin, SearchTerm $term, int $limit): ?SearchGroup
    {
        if (! AccountResource::canViewAny()) {
            return null;
        }

        $contact = $term->contact();

        $found = AccountResource::getEloquentQuery()
            ->reorder()
            ->where(function (Builder $match) use ($term, $contact): void {
                $match->where(fn (Builder $named): Builder => $term->whereNamed($named, ['last_name', 'first_name', 'middle_name']));

                if ($contact !== null) {
                    // Not a donor's: only a person with staff or administrator access is found by a contact.
                    $match->orWhereHas('user', fn (Builder $user): Builder => $user
                        ->where(fn (Builder $access): Builder => $access->whereHas('appAdminAccount')->orWhereHas('bsfStaffAccount'))
                        ->whereHas('contacts', fn (Builder $contacts): Builder => $contacts->where('kind', $contact['kind'])->where('contact', 'like', $contact['like'])));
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
            'people',
            $this->label(),
            $found->take($limit)->map(fn (Profile $profile): SearchResult => new SearchResult(
                $profile->full_name,
                collect([
                    $profile->user === null ? null : implode(', ', AccountPresenter::accessBadges($profile->user)),
                    $contact === null ? null : $profile->user?->contacts->first(fn (Contact $held): bool => str_contains(mb_strtolower($held->contact), $contact['needle']))?->contact,
                ])->filter()->implode(' · '),
                AccountResource::getUrl('view', ['record' => $profile]),
            ))->values()->all(),
            $found->count() > $limit ? AccountResource::getUrl('index', ['search' => $term->raw]) : null,
        );
    }
}
