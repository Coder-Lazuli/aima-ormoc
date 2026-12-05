<?php

namespace App\Filament\Facility\Resources\BloodDrives\Pages;

use App\Actions\CancelBloodDriveAction;
use App\Actions\InviteBloodDrivePartnerAction;
use App\Actions\RespondToBloodDriveInvitationAction;
use App\Actions\UpdateBloodDriveAction;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveInfolist;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodDrives\RelationManagers\DriveTimelineRelationManager;
use App\Filament\FacilityMark;
use App\Filament\Forms\BloodDriveSchedulePickers;
use App\Filament\Forms\Components\LocationPicker;
use App\Filament\Forms\OrganizationPartnersInput;
use App\Filament\ShareModalAction;
use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\BloodDrives\BloodDriveNotifier;
use App\Support\BloodDriveShare;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * R5.3 — one drive, and the seven things that can be done to it.
 *
 * Every mutation here is an action rather than a form save, because R5.3 gives
 * each one its own gate and its own timeline entry. Bundling them into an Edit
 * page would let a venue change and a postponement be recorded as a single
 * undifferentiated write, and would lose the `blood_drive_timeline` history the
 * requirement is built around.
 *
 * Which actions appear is decided per record rather than once:
 *
 *  - the host's administrator gets postpone / venue / organizations / cancel /
 *    revert and the invite button (R5.3-EX2);
 *  - a partner's administrator gets accept / decline / withdraw on its own
 *    invitation (R5.3-EX3), and nothing about the host's management of the
 *    drive;
 *  - anyone else gets a read-only record.
 *
 * The underlying action re-checks the same gate, so hiding a button here is a
 * courtesy rather than the enforcement point.
 *
 * Every mutating action here notifies its audience through
 * {@see BloodDriveNotifier}, inside the same
 * transaction as the change - so the success message below can name the audience
 * rather than hedging, and a refused action notifies nobody.
 */
class ViewBloodDrive extends ViewRecord
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = BloodDriveResource::class;

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getInfolistContentComponent(),
        ]);
    }

    public function getTitle(): string
    {
        return $this->getRecord()->venue_name;
    }

    public function getSubheading(): ?string
    {
        $record = $this->getRecord();

        $closed = $record->hasStarted() && ! $record->isFinished() && $this->canHostAdminister($record)
            ? '. This drive has started, so nothing about it can be changed any more.'
            : '';

        return sprintf(
            '%s · %s%s',
            $record->headedBy?->display_name ?? 'an unknown facility',
            $record->start->format(BloodDriveInfolist::WHEN),
            $closed,
        );
    }

    /**
     * @return array<Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        // NOTE: every builder below is prefixed `build`, deliberately.
        //
        // Filament resolves an action named `cancel` to a `cancelAction()`
        // method on the component (see `InteractsWithActions::resolveAction()`),
        // so a private helper called `cancelAction()` is picked up as the action
        // itself — and it returns void, so the button dies with a
        // BadMethodCallException. Naming the builders `buildXAction()` keeps them
        // out of that convention while leaving the action names themselves
        // (`cancel`, `venue`, …) readable in the tests and the markup.
        $record = $this->getRecord();

        $actions = $record->headedBy?->status === BsfStatus::Active
            ? [ShareModalAction::forDrive('shareDrive', BloodDriveShare::links($record->id), $record->id)]
            : [];

        if ($this->canHostAdminister($record)) {
            $actions[] = $record->isCancelled()
                ? $this->buildRevertAction()
                : $this->buildCancelAction();
        }

        // R5.3-EX3: the partner's own answers live in a group of their own, so a
        // partner administrator never sees host-management actions mixed in with
        // the three buttons that are actually theirs.
        $ownInvitation = $this->ownInvitation($record);

        // Drafted R5.3: partnerships close when the drive starts, so there is nothing to answer.
        if ($ownInvitation !== null && $this->canPartnerAdminister() && ! $record->hasStarted()) {
            // An accepted partner can only withdraw, so there is no decline to put in the group
            // (a null entry would break the group's rendering).
            $actions[] = ActionGroup::make(array_values(array_filter([
                $ownInvitation->isAccepted()
                    ? $this->buildWithdrawAction()
                    : $this->buildAcceptAction(),
                $ownInvitation->isAccepted() ? null : $this->buildDeclineAction(),
            ])))
                ->label('Our invitation')
                ->icon('heroicon-o-envelope')
                ->color('gray');
        }

        // Drafted R5.3: once started, nothing about a drive can be changed, cancelling included,
        // so the whole group goes (the subheading says why).
        if ($this->canHostAdminister($record) && ! $record->hasStarted()) {
            $actions[] = ActionGroup::make([
                $this->buildPostponeAction(),
                $this->buildVenueAction(),
                $this->buildOrganizationPartnersAction(),
                $this->buildBannerAction(),
                $this->buildInvitePartnerAction(),
            ])
                ->label('Manage')
                ->icon('heroicon-o-cog-6-tooth')
                ->color('gray');
        }

        return array_values(array_filter($actions));
    }

    // -------------------------------------------------------------------
    // Host-side actions (R5.3-EX2, EX9, EX10, EX12)
    // -------------------------------------------------------------------

    private function buildPostponeAction(): Action
    {
        $record = $this->getRecord();

        return Action::make('postpone')
            ->label('Postpone or reschedule')
            ->icon('heroicon-o-calendar-days')
            // R5.3-EX12: the schedule freezes on either of two conditions, and
            // a drive that has finished can never be rescheduled at all.
            ->visible(fn (): bool => ! $this->getRecord()->isFinished())
            ->disabled(fn (): bool => $this->getRecord()->hasLinks())
            ->tooltip(fn (): ?string => $this->getRecord()->hasLinks() ? 'A donation has been linked to this drive, so its schedule and venue are fixed.' : null)
            ->modalHeading('Postpone this drive?')
            ->schema([
                // A warning, not a note: the vote is lost the moment this is saved.
                Callout::make('Willing donors will be cleared')
                    ->description('Moving the schedule also clears every willing donor on this drive — a donor who voted for the old date has not voted for the new one.')
                    ->warning(),
                ...BloodDriveSchedulePickers::make('New start', 'New end'),
            ])
            ->fillForm([
                'start' => $record->start,
                'end' => $record->end,
            ])
            ->action(fn (array $data) => $this->runUpdate(
                $data,
                'Drive postponed',
                'Everyone eligible by the new date, everyone who had marked themselves willing, and the administrators of each accepted partner have been notified.',
            ));
    }

    private function buildVenueAction(): Action
    {
        $record = $this->getRecord();

        return Action::make('venue')
            ->label('Change the venue')
            ->icon('heroicon-o-map-pin')
            // R5.3-EX12's freeze: a linked drive's venue is fixed, exactly like
            // its schedule.
            ->visible(fn (): bool => ! $this->getRecord()->isFinished())
            ->disabled(fn (): bool => $this->getRecord()->hasLinks())
            ->tooltip(fn (): ?string => $this->getRecord()->hasLinks() ? 'A donation has been linked to this drive, so its schedule and venue are fixed.' : null)
            ->modalHeading('Change the venue?')
            ->schema([
                // A warning, not a note: the vote is lost the moment this is saved.
                Callout::make('Willing donors will be cleared')
                    ->description('A venue change also clears every willing donor on this drive.')
                    ->warning(),
                TextInput::make('venue_name')
                    ->label('Venue name')
                    ->required()
                    ->maxLength(255),
                // R3.6: the same picker the create page uses, so a venue change
                // behaves identically to setting one. It owns the latitude and
                // writes the longitude and address through the page state.
                LocationPicker::make('venue_latitude')
                    ->label('Location')
                    ->longitudeField('venue_longitude')
                    ->addressField('complete_address')
                    ->required(),
                Hidden::make('venue_longitude')
                    ->required(),
                TextInput::make('complete_address')
                    ->label('Complete address')
                    ->required()
                    ->maxLength(255),
            ])
            ->fillForm([
                'venue_name' => $record->venue_name,
                'venue_latitude' => $record->venue_latitude,
                'venue_longitude' => $record->venue_longitude,
                'complete_address' => $record->complete_address,
            ])
            ->action(fn (array $data) => $this->runUpdate(
                $data,
                'Venue changed',
                'Everyone eligible by the new date, everyone who had marked themselves willing, and the administrators of each accepted partner have been notified.',
            ));
    }

    private function buildOrganizationPartnersAction(): Action
    {
        $record = $this->getRecord();

        return Action::make('organizationPartners')
            ->label('Edit organization partners')
            ->icon('heroicon-o-building-office-2')
            // Drafted R5.3: organization partners freeze once the drive has started —
            // unlike schedule and venue, which also freeze on a link.
            ->visible(fn (): bool => ! $this->getRecord()->isFinished())
            ->modalHeading('Organization partners')
            ->modalDescription('Names only. Editing this does not affect anyone who marked themselves willing.')
            ->schema([
                OrganizationPartnersInput::make('organization_partners')
                    ->label('Organizations')
                    ->helperText('Names only. Type a name, then press Add or Enter. Leave empty for none.'),
            ])
            ->fillForm(['organization_partners' => $record->organization_partners ?? []])
            ->action(fn (array $data) => $this->runUpdate(
                $data,
                'Organization partners updated',
                null,
            ));
    }

    private function buildBannerAction(): Action
    {
        $record = $this->getRecord();

        return Action::make('banner')
            ->label(filled($record->banner_path) ? 'Change banner' : 'Add banner')
            ->icon('heroicon-o-photo')
            ->modalHeading('Blood drive banner')
            ->modalDescription('This optional cover image appears on the public site, donor web, and mobile app.')
            ->schema([
                CreateBloodDrive::bannerUpload(),
            ])
            ->fillForm(['banner_path' => $record->banner_path])
            ->action(fn (array $data) => $this->runUpdate(
                $data,
                'Drive banner updated',
                null,
            ));
    }

    private function buildCancelAction(): Action
    {
        return Action::make('cancel')
            ->label('Cancel this drive')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            // Drafted R5.3: only before the drive starts. From its start it has happened,
            // and its records may link to it.
            ->visible(fn (): bool => ! $this->getRecord()->hasStarted())
            ->requiresConfirmation()
            ->modalHeading('Cancel this drive?')
            ->modalDescription('The drive keeps its schedule and its partner list; only the cancellation flag is set. Willing donors are not cleared, the audience is notified, and the cancellation can be reverted until the drive starts.')
            ->action(fn () => $this->run(
                fn (BloodDrive $record, BsfStaffAccount $actor) => app(CancelBloodDriveAction::class)
                    ->cancel($record, $actor, (int) $record->version),
                'Drive cancelled',
                'Everyone eligible by the drive date, everyone who marked themselves willing, and the administrators of each accepted partner have been notified.',
            ));
    }

    private function buildRevertAction(): Action
    {
        return Action::make('revertCancellation')
            ->label('Revert the cancellation')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('warning')
            // Drafted R5.3: only before the drive starts.
            ->visible(fn (): bool => ! $this->getRecord()->hasStarted())
            ->requiresConfirmation()
            ->modalHeading('Revert this cancellation?')
            ->modalDescription('The drive becomes active again. This is only possible until the drive starts.')
            ->action(fn () => $this->run(
                fn (BloodDrive $record, BsfStaffAccount $actor) => app(CancelBloodDriveAction::class)
                    ->revert($record, $actor, (int) $record->version),
                'Cancellation reverted',
                'Everyone eligible by the drive date, everyone who marked themselves willing, and the administrators of each accepted partner have been notified.',
            ));
    }

    // -------------------------------------------------------------------
    // Partner-side actions (R5.3-EX3, EX13)
    // -------------------------------------------------------------------

    private function buildAcceptAction(): Action
    {
        return Action::make('acceptPartnership')
            ->label('Accept this invitation')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Accept this partnership?')
            ->modalDescription('Your facility becomes a partner on this drive and may link donations and units to it. This can only be answered until the drive starts.')
            ->action(fn () => $this->run(
                fn (BloodDrive $record, BsfStaffAccount $actor) => app(RespondToBloodDriveInvitationAction::class)
                    ->accept($record, $actor),
                'Invitation accepted',
                'The hosting facility administrators have been notified.',
            ));
    }

    private function buildDeclineAction(): Action
    {
        return Action::make('declinePartnership')
            ->label('Decline this invitation')
            ->icon('heroicon-o-x-mark')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Decline this invitation?')
            ->modalDescription('The invitation is removed. Returning later requires a fresh invitation from the host.')
            ->action(fn () => $this->run(
                fn (BloodDrive $record, BsfStaffAccount $actor) => app(RespondToBloodDriveInvitationAction::class)
                    ->decline($record, $actor),
                'Invitation declined',
                'The hosting facility administrators have been notified.',
            ));
    }

    private function buildWithdrawAction(): Action
    {
        return Action::make('withdrawPartnership')
            ->label('Withdraw from this partnership')
            ->icon('heroicon-o-arrow-right-start-on-rectangle')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Withdraw from this partnership?')
            ->modalDescription('The partnership is removed. Returning later requires a fresh invitation from the host.')
            ->action(fn () => $this->run(
                fn (BloodDrive $record, BsfStaffAccount $actor) => app(RespondToBloodDriveInvitationAction::class)
                    ->withdraw($record, $actor),
                'Partnership withdrawn',
                'The hosting facility administrators have been notified.',
            ));
    }

    private function buildInvitePartnerAction(): Action
    {
        return Action::make('invitePartner')
            ->label('Invite a partner facility')
            ->icon('heroicon-o-envelope')
            // Drafted R5.3: inviting closes when the drive starts (the whole Manage group
            // is withdrawn then), replacing EX13's "open indefinitely".
            ->schema([
                Select::make('partner_bsf_id')
                    ->label('Facility')
                    ->required()
                    // Only facilities this one has not already invited, and not
                    // itself — both are refused by the action as well.
                    ->options(fn (): array => $this->invitablePartnerOptions())
                    ->allowHtml()
                    ->searchable(),
            ])
            ->modalHeading('Invite a partner facility')
            ->modalDescription('Their administrators can accept or decline until the drive starts.')
            ->action(fn (array $data) => $this->run(
                fn (BloodDrive $record, BsfStaffAccount $actor) => app(InviteBloodDrivePartnerAction::class)
                    ->handle($record, $this->resolveFacility((int) $data['partner_bsf_id']), $actor),
                'Partner invited',
                'The invited facility administrators have been notified.',
            ));
    }

    // -------------------------------------------------------------------
    // Shared plumbing
    // -------------------------------------------------------------------

    /**
     * Run a mutation and refresh, reporting a refusal rather than leaving a
     * dead modal.
     *
     * The action has already enforced its gate, so reaching a refusal here means
     * the record changed underneath the page or the caller reached the action
     * directly — either way a silent success would be worse than a message.
     *
     * @param  callable(BloodDrive, BsfStaffAccount): mixed  $operation
     */
    private function run(callable $operation, string $successTitle, ?string $successBody): void
    {
        $record = $this->getRecord();

        try {
            $operation($record, self::actor());
        } catch (ValidationException $exception) {
            Notification::make()
                ->danger()
                ->title('Unable to record that change')
                ->body(collect($exception->errors())->flatten()->first())
                ->send();

            return;
        } catch (AuthorizationException) {
            Notification::make()
                ->danger()
                ->title('Only an administrator of the facility concerned can do that.')
                ->send();

            return;
        }

        $notification = Notification::make()->success()->title($successTitle);

        if ($successBody !== null) {
            $notification->body($successBody);
        }

        $notification->send();

        $this->refreshDrive();
    }

    /**
     * After a change: reload the drive and build the header actions again, so the buttons follow its new state at
     * once. Which of Cancel and Revert the page offers, and whether the invitation and management groups exist, is
     * decided when the actions are built, before the change ran.
     */
    private function refreshDrive(): void
    {
        $this->getRecord()->refresh();
        $this->cachedHeaderActions = [];
        $this->cacheInteractsWithHeaderActions();
        $this->fillForm();
        $this->dispatch('timeline-changed');
    }

    /**
     * UpdateBloodDriveAction needs the OCC base version so a concurrent first
     * link wins rather than both writes succeeding (R5.3-TAC17).
     *
     * @param  array<string, mixed>  $data
     */
    private function runUpdate(array $data, string $successTitle, ?string $successBody): void
    {
        $this->run(
            fn (BloodDrive $record, BsfStaffAccount $actor) => app(UpdateBloodDriveAction::class)
                ->handle($record, $data, $actor, (int) $record->version),
            $successTitle,
            $successBody,
        );
    }

    /**
     * R5.3-EX2: an ADMINISTRATOR of the *hosting* facility. Checked here so the
     * buttons do not appear to someone who would only get a refusal.
     */
    private function canHostAdminister(BloodDrive $record): bool
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        return $staff !== null
            && $staff->isActive()
            && $staff->role === BsfStaffRole::Administrator->value
            && (int) $record->headed_by_verified_bsf === (int) $staff->bsf_verified_id;
    }

    /**
     * R5.3-EX3: an ADMINISTRATOR of the invited facility. The host does not
     * qualify — a host administrator passes an "is an administrator" test but
     * has no standing to answer on a partner's behalf.
     */
    private function canPartnerAdminister(): bool
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        return $staff !== null
            && $staff->isActive()
            && $staff->role === BsfStaffRole::Administrator->value;
    }

    /**
     * This facility's own invitation row, or null when it has none.
     *
     * Nullable because R5.3-AC7 deletes the row on decline or withdrawal, so
     * "no row" and "answered" are different states rather than one.
     */
    private function ownInvitation(BloodDrive $record): ?BloodDriveBsfPartner
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if ($staff === null) {
            return null;
        }

        return $record->partners()
            ->where('partner_bsf_id', $staff->bsf_verified_id)
            ->first();
    }

    /**
     * Verified facilities this one has not already invited, minus itself.
     *
     * @return array<int, string>
     */
    private function invitablePartnerOptions(): array
    {
        $record = $this->getRecord();

        $alreadyInvited = $record->partners()->pluck('partner_bsf_id');

        return BsfVerified::query()
            ->where('status', BsfStatus::Active)
            ->whereKeyNot($record->headed_by_verified_bsf)
            ->whereNotIn('id', $alreadyInvited)
            ->orderBy('display_name')
            ->get()
            ->mapWithKeys(fn (BsfVerified $facility): array => [$facility->getKey() => FacilityMark::option($facility)])
            ->all();
    }

    private function resolveFacility(int $id): BsfVerified
    {
        return BsfVerified::query()->findOrFail($id);
    }

    private static function actor(): BsfStaffAccount
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if ($staff === null) {
            throw new \LogicException('No BSF staff account is available for the current user.');
        }

        return $staff;
    }

    /**
     * @return array<class-string>
     */
    public function getRelationManagers(): array
    {
        return [
            DriveTimelineRelationManager::class,
        ];
    }
}
