<?php

namespace App\Filament\Resources\Users\Accounts;

use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Models\User;
use App\Services\Access\GrantableAccess;
use App\Services\Access\ManageableAccounts;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

/**
 * R1.18, R1.21: the queues of the list of people, shared by the admin panel and the facility
 * panel. Rows are profiles, and every queue but Blocked is about the account the person holds. (The
 * donors with no account have their own page under Donors, not a queue here.) The queues are tabs on the Users page (ShowsAccountTabs), except Blocked, which is its
 * own sidebar item (HasPersonsNavigation); each narrows whatever the page already shows. A blocked person is in the Blocked queue only (R2.2).
 */
class AccountTabs
{
    /**
     * The queues this actor has, in order: All (named Staff for a blood station administrator, whose
     * whole list is their own staff), All Staff (app admin: every facility's staff), Staff (a blood bank
     * administrator's own facility), Pending, No
     * contact, Suspended (app admin only) and Blocked.
     *
     * @return array<string, Tab>
     */
    public static function forActor(User $actor): array
    {
        $rules = app(ManageableAccounts::class);

        $tabs = [
            'all' => Tab::make($rules->listsOnlyOwnStaff($actor) ? 'Staff' : 'All')
                ->modifyQueryUsing(fn (Builder $query): Builder => self::notBlocked($query)),
        ];

        // The app administrator's view of everyone who works at a facility, across all of them.
        if (app(GrantableAccess::class)->isActiveAppAdmin($actor)) {
            $tabs['all_staff'] = Tab::make('All Staff')
                ->modifyQueryUsing(fn (Builder $query): Builder => self::notBlocked($query)->whereHas('user.bsfStaffAccount'));
        }

        if ($rules->hasOwnStaffQueue($actor)) {
            $facility = $actor->bsfStaffAccount->bsf_verified_id;

            $tabs['staff'] = Tab::make('Staff')
                ->modifyQueryUsing(fn (Builder $query): Builder => self::notBlocked($query)
                    ->whereHas('user.bsfStaffAccount', fn (Builder $account) => $account->where('bsf_verified_id', $facility)));
        }

        $tabs['pending'] = Tab::make('Pending')
            ->modifyQueryUsing(fn (Builder $query): Builder => self::notBlocked($query)
                ->whereHas('user', fn (Builder $user) => $user->where('activation_pending', true)->whereHas('contacts')));

        $tabs['no_contact'] = Tab::make('No contact')
            ->modifyQueryUsing(fn (Builder $query): Builder => self::notBlocked($query)
                ->whereHas('user', fn (Builder $user) => $user->whereDoesntHave('contacts')));

        // The app administrator's queue of suspended staff and donor accounts, the one the dashboard counts.
        if (app(GrantableAccess::class)->isActiveAppAdmin($actor)) {
            $tabs['suspended'] = Tab::make('Suspended')
                ->modifyQueryUsing(fn (Builder $query): Builder => self::notBlocked($query)
                    ->whereHas('user', fn (Builder $user) => $user
                        ->whereHas('bsfStaffAccount', fn (Builder $staff) => $staff->where('suspended', true))
                        ->orWhereHas('donorAccount', fn (Builder $donor) => $donor->where('active_status', DonorAccountStatus::Suspended->value))));
        }

        if ($rules->reachesBlockedPeople($actor)) {
            $tabs['blocked'] = Tab::make('Blocked')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('block_status', ProfileBlockStatus::Blocked->value));
        }

        return $tabs;
    }

    private static function notBlocked(Builder $query): Builder
    {
        return $query->where('block_status', '!=', ProfileBlockStatus::Blocked->value);
    }
}
