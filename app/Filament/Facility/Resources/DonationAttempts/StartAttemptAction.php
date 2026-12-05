<?php

namespace App\Filament\Facility\Resources\DonationAttempts;

use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Resources\DonationAttempts\Pages\RecordDonationAttempt;
use App\Models\Donor;
use App\Support\DonorAge;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;

/**
 * R4.1: starting a donation attempt, from the donor's own page.
 *
 * The button opens the Record donation attempt wizard with this donor already picked on the
 * Person step; the source (this blood bank or a drive) is still chosen first, as for anyone,
 * and the wizard asks for the rest. It is always shown to staff who may record attempts, and
 * only enabled when the donor is eligible (Donor::isEligibleForAttempt()), with the reason on
 * hover. The same rule is enforced again by the wizard's person step and by
 * StartDonationAttemptAction, so this is not the only guard.
 */
class StartAttemptAction
{
    public static function make(string $name = 'startAttempt'): Action
    {
        return Action::make($name)
            ->label('Start donation attempt')
            ->icon(Heroicon::OutlinedPlusCircle)
            ->visible(fn (Donor $record): bool => DonationAttemptResource::canCreate()
                && $record->profile?->block_status !== ProfileBlockStatus::Blocked)
            ->disabled(fn (Donor $record): bool => ! $record->isEligibleForAttempt())
            ->tooltip(fn (Donor $record): ?string => self::whyNot($record))
            ->url(fn (Donor $record): string => RecordDonationAttempt::getUrl(['donor' => $record->getKey()]));
    }

    /** The reason the action is disabled, for its tooltip; null when it is not. */
    private static function whyNot(Donor $donor): ?string
    {
        $standing = $donor->eligibility();

        return match (true) {
            $standing['eligible'] => null,
            // B75: an attempt at this bank is said; one at another bank is only "not available".
            $standing['open_attempt'] !== null => (int) $standing['open_attempt']->blood_bank_id === (int) Filament::getTenant()?->getKey()
                ? 'This donor already has a donation attempt in progress.'
                : 'This donor is not available.',
            $standing['too_old'] => 'This donor is over the age limit for donating ('.DonorAge::MAXIMUM.').',
            $standing['deferred'] => 'This donor is deferred.',
            default => 'This donor donated recently and can donate again on '.$standing['can_donate_again_on']?->format('M j, Y').'.',
        };
    }
}
