<?php

namespace App\Filament\Facility\Resources\Donors\RelationManagers;

use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ViewDonationAttempt;
use App\Models\BloodDrive;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Services\Access\ManageableAccounts;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * R4.4, R4.1: the donor's donation attempts at this blood bank, newest first, on the donor's page.
 *
 * Only this blood bank's own attempts are listed. An attempt at another facility is not shown, nor
 * which facility it is at: the donor's page says only that they are currently donating elsewhere
 * (Availability). A blocked donor's attempts follow DonationAttemptPolicy::view (R2.2): closed to
 * staff and open, read-only, to the administrators who may lift the block.
 *
 * Read-only. A row opens the attempt's own page when the actor may view it.
 */
class DonationAttemptsRelationManager extends RelationManager
{
    protected static string $relationship = 'donationAttempts';

    protected static ?string $title = 'Donation attempts';

    public static function canViewForRecord(Model $ownerRecord, string $pageName): bool
    {
        $user = Filament::auth()->user();

        if ($user === null || ! $user->can('viewAny', DonationAttempt::class)) {
            return false;
        }

        /** @var Donor $ownerRecord */
        $profile = $ownerRecord->profile;

        return $profile?->block_status !== ProfileBlockStatus::Blocked
            || app(ManageableAccounts::class)->canLiftBlock($user, $profile);
    }

    public function table(Table $table): Table
    {
        return $table
            ->description('At this blood bank only. Attempts at other facilities are not shown.')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                // The tenancy scope is only added inside a real panel request; this bank's rule is stated here.
                ->where('donation_attempts.blood_bank_id', Filament::getTenant()?->getKey())
                ->with([
                    'bloodDrive' => fn ($drive) => $drive->withoutGlobalScopes(),
                    'timeline' => fn ($timeline) => $timeline->where('action', DonationAction::Deferred->value),
                ]))
            ->defaultSort('started_at', 'desc')
            ->columns([
                TextColumn::make('started_at')
                    ->label('Started')
                    ->moment()
                    ->sortable(),
                TextColumn::make('source')
                    ->label('Source')
                    ->state(fn (DonationAttempt $record): string => $record->bloodDrive instanceof BloodDrive
                        ? $record->bloodDrive->venue_name
                        : 'This blood bank'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge(),
                TextColumn::make('outcome')
                    ->label('Outcome')
                    ->state(fn (DonationAttempt $record): ?string => self::outcome($record))
                    ->description(fn (DonationAttempt $record): ?string => $record->status === DonationAttemptStatus::Deferred ? $record->outcome_notes : null)
                    ->wrap()
                    ->placeholder('—'),
                TextColumn::make('ended_at')
                    ->label('Ended')
                    ->moment()
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->recordUrl(fn (DonationAttempt $record): ?string => Filament::auth()->user()?->can('view', $record)
                ? ViewDonationAttempt::getUrl(['record' => $record])
                : null)
            ->emptyStateHeading('No donation attempts at this blood bank')
            ->paginated([10, 25]);
    }

    /**
     * What came of the attempt, beyond its status: the deferral it ended in, or the reason it was cancelled.
     */
    private static function outcome(DonationAttempt $attempt): ?string
    {
        return match ($attempt->status) {
            DonationAttemptStatus::Deferred => self::deferral($attempt),
            DonationAttemptStatus::DonorCancelled, DonationAttemptStatus::BloodBankCancelled => $attempt->outcome_notes,
            default => null,
        };
    }

    private static function deferral(DonationAttempt $attempt): string
    {
        $entry = $attempt->timeline->sortByDesc('occured_at')->first();

        if ($entry === null) {
            return 'Deferred';
        }

        if ($entry->isVoided()) {
            return 'Deferral lifted';
        }

        $severity = DeferralSeverity::tryFrom((string) ($entry->details['severity'] ?? ''));
        $until = $entry->details['deferred_until'] ?? null;

        return match (true) {
            $severity === null => 'Deferred',
            $severity->isTemporary() && $until !== null => 'Temporary deferral until '.Carbon::parse($until)->format('M j, Y'),
            default => $severity->getLabel().' deferral',
        };
    }
}
