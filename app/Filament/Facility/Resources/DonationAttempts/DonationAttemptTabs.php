<?php

namespace App\Filament\Facility\Resources\DonationAttempts;

use App\Enums\DonationAttemptStatus;
use App\Models\DonationAttempt;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.1: the Donations list is one list in tabs, as Our Units is. A facility's queue is mostly ended attempts once it
 * has been running for a day, so it opens on the ones in progress; the ended ones have a tab for how they ended, and
 * All shows everything. A tab only narrows the page's own query, so no attempt is withheld from the facility.
 */
class DonationAttemptTabs
{
    /** The tab the list opens on. */
    public const DEFAULT = 'in_progress';

    /**
     * @return array<string, Tab>
     */
    public static function forFacility(): array
    {
        $tabs = [
            'all' => 'All',
            'in_progress' => 'In progress',
            'donated' => 'Donated',
            'deferred' => 'Deferred',
            'cancelled' => 'Cancelled',
        ];

        return collect($tabs)
            ->map(fn (string $label, string $key): Tab => $key === 'all'
                ? Tab::make($label)
                : Tab::make($label)->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn(
                    (new DonationAttempt)->qualifyColumn('status'),
                    array_map(fn (DonationAttemptStatus $status): string => $status->value, self::statusesFor($key)),
                )))
            ->all();
    }

    /**
     * The statuses an attempt on the tab can have, which are the choices of the Status filter there. In progress is
     * the five waiting stages; the ended tabs have only their own.
     *
     * @return list<DonationAttemptStatus>
     */
    public static function statusesFor(?string $tab): array
    {
        return match ($tab) {
            'in_progress' => array_values(array_filter(DonationAttemptStatus::cases(), fn (DonationAttemptStatus $status): bool => $status->isOpen())),
            'donated' => [DonationAttemptStatus::Donated],
            'deferred' => [DonationAttemptStatus::Deferred],
            'cancelled' => [DonationAttemptStatus::DonorCancelled, DonationAttemptStatus::BloodBankCancelled],
            default => DonationAttemptStatus::cases(),
        };
    }
}
