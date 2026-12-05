<?php

namespace App\Filament\Facility\Resources\BloodDrives;

use Filament\Facades\Filament;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

/**
 * R5.3: the Blood drives list is one list in tabs, as Our Units is. A drive's time phase and its cancellation are
 * independent (a drive can be ongoing and cancelled), so each drive is on exactly one of Upcoming, Ongoing, Finished
 * and Cancelled: a cancelled drive is on Cancelled, whatever its phase, and on none of the others. Invitations lists
 * the drives this facility has been invited to partner on and has not answered yet; they are Upcoming too, since an
 * invitation can only be answered before the drive starts. A tab only narrows the page's own query, which is limited
 * to the drives the facility hosts or partners on.
 */
class BloodDriveTabs
{
    public static function confirmedParticipation(Builder $query): Builder
    {
        $facilityId = Filament::getTenant()?->getKey();

        return $query->where(fn (Builder $participating): Builder => $participating
            ->where('headed_by_verified_bsf', $facilityId)
            ->orWhereHas('partners', fn (Builder $partner): Builder => $partner
                ->where('partner_bsf_id', $facilityId)
                ->whereNotNull('accepted_at')));
    }

    /** The tab the list opens on. */
    public const DEFAULT = 'upcoming';

    /** The tabs on which the drive that starts soonest comes first; on the others the most recent one does. */
    public const SOONEST_FIRST = ['invitations', 'upcoming', 'ongoing'];

    /**
     * @return array<string, Tab>
     */
    public static function forFacility(): array
    {
        $facilityId = Filament::auth()->user()?->bsfStaffAccount?->bsf_verified_id;

        return [
            'all' => Tab::make('All'),

            'invitations' => Tab::make('Invitations')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->whereNull('cancelled_at')
                    ->upcoming()
                    ->whereHas('partners', fn (Builder $partner): Builder => $partner
                        ->where('partner_bsf_id', $facilityId)
                        ->whereNull('accepted_at'))),

            'upcoming' => Tab::make('Upcoming')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNull('cancelled_at')->upcoming()),

            'ongoing' => Tab::make('Ongoing')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNull('cancelled_at')->ongoing()),

            'finished' => Tab::make('Finished')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNull('cancelled_at')->finished()),

            'cancelled' => Tab::make('Cancelled')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->cancelled()),
        ];
    }
}
