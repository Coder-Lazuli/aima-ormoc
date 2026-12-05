<?php

namespace App\Filament\Facility\Resources\BloodDrives;

use App\Actions\CancelBloodDriveInvitationAction;
use App\Enums\BsfStaffRole;
use App\Filament\Facility\Resources\BloodDrives\Pages\ViewBloodDrive;
use App\Filament\FacilityMark;
use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Validation\ValidationException;

/**
 * R5.3 — what a drive is, and how far along it is.
 *
 * Everything here is derived or read-only. The drive has no status column to
 * show (R5.3-EX5 derives its phase from `start`/`end` and treats cancellation as
 * an independent overlay), so the phase and the cancellation are computed rather
 * than read.
 *
 * The schedule and venue are shown *without* an edit affordance, because
 * R5.3-EX12's freeze is conditional — an editable-looking field that silently
 * refuses is worse than one that is plainly not editable here. Changing them is
 * an action with its own confirmation and its own timeline entry.
 */
class BloodDriveInfolist
{
    /** "Saturday, October 3, 2026 at 8:00 AM". */
    public const WHEN = 'l, F j, Y \a\t g:i A';

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('Blood drive')
                ->columnSpanFull()
                ->persistTabInQueryString('drive-tab')
                ->tabs([
                    Tab::make(__('Overview'))
                        ->columns(1)
                        ->schema([
                            Grid::make(['default' => 1, 'md' => 3])
                                ->key('drive-stats')
                                ->schema([
                                    Stat::make(__('Willing donors'), fn (BloodDrive $record): int => $record->willingDonorCount())
                                        ->key('willing-donors')
                                        ->description(__('Donors who intend to attend. Active accounts only.')),
                                    Stat::make(__('Partner facilities'), fn (BloodDrive $record): int => $record->partners()->whereNotNull('accepted_at')->count())
                                        ->key('partner-facilities')
                                        ->description(__('Facilities joining this drive.'))
                                        ->descriptionIcon(Heroicon::ChevronRight)
                                        ->url(fn (BloodDrive $record): string => BloodDriveResource::getUrl('view', ['record' => $record, 'drive-tab' => 'partners']).'#drive-partner-facilities'),
                                    Stat::make(__('Pending invitations'), fn (BloodDrive $record): int => $record->partners()->whereNull('accepted_at')->count())
                                        ->key('pending-invitations')
                                        ->description(__('Awaiting a facility’s response.'))
                                        ->descriptionIcon(Heroicon::ChevronRight)
                                        ->url(fn (BloodDrive $record): string => BloodDriveResource::getUrl('view', ['record' => $record, 'drive-tab' => 'partners']).'#drive-invited-facilities'),
                                ]),
                            self::driveSection(),
                            self::recordsSection(),
                        ]),
                    Tab::make(__('Partners'))
                        ->id('partners')
                        ->columns(1)
                        ->schema([self::partnersSection(), self::invitedSection(), self::organizationsSection()]),
                    Tab::make(__('History'))
                        ->columns(1)
                        ->schema(fn (ViewBloodDrive $livewire): array => [
                            $livewire->getRelationManagersContentComponent(),
                        ]),
                ]),
        ]);
    }

    private static function driveSection(): Section
    {
        return Section::make('Drive')
            ->description('Who hosts the drive, and when and where it happens.')
            ->schema([
                TextEntry::make('phase')
                    ->label('Phase')
                    ->badge()
                    ->state(fn (BloodDrive $record): string => match (true) {
                        $record->isFinished() => 'Finished',
                        $record->isOngoing() => 'Ongoing',
                        default => 'Upcoming',
                    })
                    ->color(fn (BloodDrive $record): string => match (true) {
                        $record->isFinished() => 'gray',
                        $record->isOngoing() => 'success',
                        default => 'info',
                    }),
                // R5.3-EX5: separate from the phase, and independently true. A
                // drive may be ongoing *and* cancelled, and may finish still
                // carrying the flag.
                TextEntry::make('cancellation')
                    ->label('Cancellation')
                    ->badge()
                    ->state(fn (BloodDrive $record): string => match (true) {
                        $record->isCancelled() && $record->isFinished() => 'Cancelled (drive has finished)',
                        $record->isCancelled() => 'Cancelled',
                        default => 'Not cancelled',
                    })
                    ->color(fn (BloodDrive $record): string => $record->isCancelled() ? 'danger' : 'gray'),
                TextEntry::make('headedBy.display_name')
                    ->label('Hosted by')
                    ->formatStateUsing(FacilityMark::cell('headedBy')),
                TextEntry::make('venue_name')
                    ->label('Venue')
                    ->icon('heroicon-o-map-pin')
                    ->copyable()
                    ->copyMessage('Copied'),
                // Written out the way a person would say it: the weekday, the date and
                // the time of day, not a database timestamp.
                TextEntry::make('start')
                    ->label('Starts')
                    ->dateTime(self::WHEN),
                TextEntry::make('end')
                    ->label('Ends')
                    ->dateTime(self::WHEN),
            ])
            ->columns(2);
    }

    private static function organizationsSection(): Section
    {
        return Section::make(__('Organization partners'))
            ->schema([
                // R5.3-EX4: names only. No account, no accept/decline state,
                // so there is nothing to link to and nothing beyond the names.
                TextEntry::make('organization_partners')
                    ->hiddenLabel()
                    ->badge()
                    ->state(fn (BloodDrive $record): array|string => is_array($record->organization_partners)
                        ? $record->organization_partners
                        : [])
                    ->placeholder('None'),
            ])
            ->columns(1);
    }

    /** The facilities taking part: accepted partnerships only (R5.3-AC4). */
    private static function partnersSection(): Section
    {
        return Section::make('Partner facilities')
            ->id('drive-partner-facilities')
            ->description('Facilities that accepted the invitation and are taking part in this drive.')
            ->schema([
                TextEntry::make('participating_facilities')
                    ->hiddenLabel()
                    ->state(fn (BloodDrive $record): array => self::facilities($record, accepted: true))
                    ->listWithLineBreaks()
                    ->bulleted()
                    ->placeholder('No facility has accepted yet.')
                    ->columnSpanFull(),
            ])
            ->columns(1);
    }

    /**
     * Invitations still waiting for an answer. A declined or withdrawn one is deleted (R5.3-AC7),
     * so it is not listed; the timeline keeps that history.
     */
    /**
     * Invitations still waiting for an answer, one row each with its own Cancel for the host's
     * administrator (drafted R5.3). A declined or withdrawn one is deleted (R5.3-AC7), so it is
     * not listed; the timeline keeps that history.
     */
    private static function invitedSection(): Section
    {
        return Section::make('Invited facilities')
            ->id('drive-invited-facilities')
            ->description('Facilities that have been invited and have not answered yet.')
            ->schema(fn (BloodDrive $record): array => self::invitationRows($record))
            ->columns(1);
    }

    /**
     * @return array<int, mixed>
     */
    private static function invitationRows(BloodDrive $record): array
    {
        $rows = $record->partners()
            ->whereNull('accepted_at')
            ->with('partnerBsf')
            ->orderByDesc('invited_at')
            ->get();

        if ($rows->isEmpty()) {
            return [Text::make('No invitation is waiting for an answer.')->color('gray')];
        }

        return $rows->map(fn (BloodDriveBsfPartner $row) => Flex::make([
            Text::make(sprintf(
                '%s, invited %s',
                $row->partnerBsf?->getFilamentName() ?? 'A facility',
                $row->invited_at->format('M j, Y g:i A'),
            )),
            Actions::make([
                Action::make('cancelInvitation'.$row->partner_bsf_id)
                    ->label('Cancel')
                    ->color('danger')
                    ->size('sm')
                    ->visible(fn (): bool => self::canCancelInvitations($record))
                    ->requiresConfirmation()
                    ->modalHeading('Cancel this invitation?')
                    ->modalDescription(fn (): string => sprintf(
                        'The invitation to %s is removed and its administrators are told. You can invite it again until the drive starts.',
                        $row->partnerBsf?->getFilamentName() ?? 'this facility',
                    ))
                    ->action(function () use ($record, $row): void {
                        try {
                            app(CancelBloodDriveInvitationAction::class)->handle(
                                $record,
                                $row->partnerBsf,
                                Filament::auth()->user()->bsfStaffAccount,
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->danger()
                                ->title('Unable to cancel the invitation')
                                ->body((string) collect($exception->errors())->flatten()->first())
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title('Invitation cancelled')
                            ->body('The invited facility\'s administrators have been notified.')
                            ->send();
                    }),
            ])->key('invited'.$row->partner_bsf_id)->grow(false),
        ])->verticallyAlignCenter())->all();
    }

    /** The host's administrator, on a drive that has not started (the action refuses anyone else). */
    private static function canCancelInvitations(BloodDrive $record): bool
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        return $staff !== null
            && $staff->isActive()
            && $staff->role === BsfStaffRole::Administrator->value
            && (int) $staff->bsf_verified_id === (int) $record->headed_by_verified_bsf
            && ! $record->hasStarted();
    }

    private static function recordsSection(): Section
    {
        return Section::make('Records')
            ->description('Who recorded the drive, and who cancelled it.')
            ->schema([
                TextEntry::make('createdBy.user.name')
                    ->label('Created by')
                    // R5.3-TAC7: an ADMINISTRATOR, and the column's own
                    // comment says so.
                    ->helperText('Recorded by the administrator who hosted the drive.'),
                TextEntry::make('cancelledBy.user.name')
                    ->label('Cancelled by')
                    ->placeholder('—'),
            ])
            ->columns(2);
    }

    /**
     * Facility names with when they joined or were invited, newest first.
     *
     * @return list<string>
     */
    private static function facilities(BloodDrive $record, bool $accepted): array
    {
        return $record->partners()
            ->with('partnerBsf')
            ->get()
            ->filter(fn (BloodDriveBsfPartner $row): bool => $row->isAccepted() === $accepted)
            ->sortByDesc(fn (BloodDriveBsfPartner $row) => $accepted ? $row->accepted_at : $row->invited_at)
            ->map(fn (BloodDriveBsfPartner $row): string => sprintf(
                '%s, %s %s',
                $row->partnerBsf?->getFilamentName() ?? 'A facility',
                $accepted ? 'joined' : 'invited',
                ($accepted ? $row->accepted_at : $row->invited_at)->format('M j, Y g:i A'),
            ))
            ->values()
            ->all();
    }
}
