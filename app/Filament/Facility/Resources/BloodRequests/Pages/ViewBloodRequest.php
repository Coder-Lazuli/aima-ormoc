<?php

namespace App\Filament\Facility\Resources\BloodRequests\Pages;

use App\Actions\CancelBloodRequestAction;
use App\Actions\PublishBloodRequestAction;
use App\Enums\RequestUnitStatus;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Pages\NetworkStock;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestDisplay;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodRequests\RelationManagers\RequestBatchesRelationManager;
use App\Filament\Facility\Resources\BloodRequests\RelationManagers\TimelineRelationManager;
use App\Filament\Facility\Resources\BloodRequests\RelationManagers\UnitsRelationManager;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\DonationAttempts\Pages\RecordDonationAttempt;
use App\Filament\Facility\Resources\Donors\DonorResource;
use App\Filament\FacilityMark;
use App\Filament\Infolist\Components\RequestProgressionEntry;
use App\Filament\ShareModalAction;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\OpenRequestFinder;
use App\Services\BloodRequests\PaperRequestReference;
use App\Services\BloodRequests\RequestActionReasons;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Support\BloodDropIcon;
use App\Support\RequestShare;
use App\Support\ShortCode;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

/**
 * R5.1: one request, read-only apart from the two actions that are themselves
 * decisions rather than field edits.
 *
 * Slot progress is not editable here. R5.2 derives a slot's status from the
 * event that happened to it in another table, and never from a status pick, so
 * the only thing staff can do to a slot in this phase is watch it move.
 */
class ViewBloodRequest extends ViewRecord
{
    use HasGroupedBreadcrumbs {
        getBreadcrumbs as private groupedBreadcrumbs;
    }

    protected static string $resource = BloodRequestResource::class;

    /** Identify the request and its current priority in the native page heading. */
    public function getHeading(): string
    {
        $record = $this->getRecord();

        return BloodRequestDisplay::statusLabel($record).' '.BloodRequestDisplay::bloodType($record).' request';
    }

    /** Patient identity stays with the administering facility. */
    public function getSubheading(): string
    {
        $record = $this->getRecord();

        return $this->isOwn($record)
            ? BloodRequestDisplay::patientName($record)
            : $record->fromBsfVerified->display_name;
    }

    /**
     * R4.2.8: opening a request settles any linked unit that has passed its
     * expiration, so its slots report what is true instead of showing a unit
     * that can no longer be used.
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        app(BloodUnitExpiry::class)->settleLinkedTo($this->getRecord());
    }

    public function infolist(Schema $schema): Schema
    {
        $record = $this->record();

        return $schema
            ->record($record)
            ->components([
                // R5.1: where the request stands over its slots. The requesting facility's own, since the patient and the
                // crossmatches are its (R7.4); another facility's request has none here.
                Section::make('Progression')
                    ->description('Follow this request from its making to the issue of its units.')
                    ->hiddenLabel()
                    ->visible(fn (BloodRequest $record): bool => $this->isOwn($record))
                    ->schema([
                        RequestProgressionEntry::make('request_progression')
                            ->hiddenLabel()
                            ->columnSpanFull(),
                    ]),
                Section::make('Request Summary')
                    ->description('Review the blood requirement and fulfillment progress.')
                    ->schema([
                        TextEntry::make('patient_name')
                            ->label('Patient')
                            ->visible(fn (BloodRequest $record): bool => $this->isOwn($record))
                            ->state(fn (BloodRequest $record): string => BloodRequestDisplay::patientName($record))
                            ->placeholder('Anonymized'),
                        // R5.1: the physician who ordered it, seen where the patient's name is and by no one else.
                        TextEntry::make('physician')
                            ->label('Physician')
                            ->visible(fn (BloodRequest $record): bool => $this->isOwn($record))
                            ->placeholder('Anonymized'),
                        TextEntry::make('blood_type')
                            ->label('Blood type')
                            ->state(fn (BloodRequest $record): string => BloodRequestDisplay::bloodType($record)),
                        // R5.1: status is derived, never set, and is the single
                        // value this page exists to report.
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->color(fn (BloodRequest $record): string => $record->status->getColor())
                            // R5.1: the slot picture behind the derived status ("2 of 3 still needed").
                            ->helperText(fn (BloodRequest $record): string => BloodRequestDisplay::slotProgress($record)),
                        TextEntry::make('is_emergency')
                            ->label('Priority')
                            ->badge()

                            ->color(fn (BloodRequest $record): string => $record->is_emergency ? 'danger' : 'gray')
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Emergency' : 'Regular'),
                        // R7.4: the donations ongoing toward the request, the same figure the public card gives (the
                        // open attempts bound to it; a slot only appears once a donation is collected).
                        TextEntry::make('donations_ongoing')
                            ->label('Donations ongoing')
                            ->state(fn (BloodRequest $record): int => $record->ongoingAttempts()->count()),
                        TextEntry::make('id')
                            ->label('Reference')
                            ->fontFamily(FontFamily::Mono)
                            ->icon(Heroicon::ClipboardDocument)
                            ->copyable()
                            ->copyMessage('Copied'),
                        // R5.1: a non-null from_unverified_bsf_id means the
                        // request is on behalf of an unverified facility's
                        // patient. Such a request is created exclusively for one
                        // triggering donation or earmark and can never be
                        // published, so naming the origin matters.
                        TextEntry::make('fromBsfUnverified.display_name')
                            ->label('Patient’s facility')
                            ->visible(fn (BloodRequest $record): bool => $this->isOwn($record) && $record->from_unverified_bsf_id !== null),
                        // R5.2: the donation or the unit this paper request was made for, since no list shows it.
                        TextEntry::make('paper_origin')
                            ->label('Made for')
                            ->state(fn (BloodRequest $record): ?string => ($attempt = app(PaperRequestReference::class)->attemptId($record)) !== null
                                ? 'Donation attempt #'.$attempt
                                : (($unit = app(PaperRequestReference::class)->unitSerial($record)) === null ? null : 'Blood unit '.ShortCode::of($unit)))
                            ->url(fn (BloodRequest $record): ?string => ($attempt = app(PaperRequestReference::class)->attemptId($record)) !== null
                                ? DonationAttemptResource::getUrl('view', ['record' => $attempt])
                                : (($unit = app(PaperRequestReference::class)->unitSerial($record)) === null ? null : BloodUnitResource::getUrl('view', ['record' => $unit])))
                            ->color('primary')
                            ->visible(fn (BloodRequest $record): bool => $this->isOwn($record) && $record->from_unverified_bsf_id !== null),
                        TextEntry::make('paper_note')
                            ->label('Handled from')
                            ->state('Use the linked donation or blood unit to fulfill this request. Cancelling or redirecting the donation, or releasing the unit, ends the request. You can still correct the patient\'s name here.')
                            ->columnSpanFull()
                            ->visible(fn (BloodRequest $record): bool => $this->isOwn($record) && $record->from_unverified_bsf_id !== null),
                    ])
                    ->columns(2),
                Section::make('Publication and record')
                    ->description($record->published_at === null
                        ? 'Review who recorded this request. Publish it when you need network help; you cannot undo publication.'
                        : 'Review who recorded and published this request. You can cancel it to stop further fulfillment; you cannot undo publication.')
                    ->schema([
                        TextEntry::make('fromBsfVerified.display_name')
                            ->label('Managing facility')
                            ->formatStateUsing(FacilityMark::cell('fromBsfVerified')),
                        // Publishing is one-way, so the button that offers it is
                        // gone once it is done - this chip is what replaces it.
                        TextEntry::make('published_at')
                            ->label('Visibility')
                            ->badge()

                            ->state(fn (BloodRequest $record): string => BloodRequestDisplay::publishLabel($record))
                            ->color(fn (BloodRequest $record): string => $record->published_at === null ? 'gray' : 'success'),
                        TextEntry::make('published_at')
                            ->label('Published')
                            ->moment()
                            ->visible(fn (BloodRequest $record): bool => $record->published_at !== null),
                        TextEntry::make('publishedBy.user.name')
                            ->label('Published by')
                            ->visible(fn (BloodRequest $record): bool => $record->published_at !== null),
                        TextEntry::make('requested_at')
                            ->label('Requested')
                            ->moment(),
                        TextEntry::make('requestedBy.user.name')
                            ->label('Recorded by'),
                        // R5.1: the recomputer rewrites updated_by on every derived status change, so this is
                        // the honest "last moved" marker beside a status nobody set by hand.
                        TextEntry::make('updatedBy.user.name')
                            ->label('Updated by'),
                    ])
                    ->columns(2),
            ])->columns(1);
    }

    /**
     * R5.1: the summary and the two tables are one tab strip, as a blood unit's page is. The share handoff stays
     * inside Overview, where the request it belongs to is read.
     */
    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): string
    {
        return 'Overview';
    }

    public function getContentTabIcon(): Heroicon
    {
        return Heroicon::OutlinedClipboardDocumentList;
    }

    /** Filament builds the combined strip uncontained; wrap it in the usual card. */
    public function getRelationManagersContentComponent(): Component
    {
        $component = parent::getRelationManagersContentComponent();

        return $component instanceof Tabs ? $component->contained() : $component;
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish')
                ->label('Publish')
                ->icon('heroicon-o-megaphone')
                ->requiresConfirmation()
                ->modalHeading('Publish this request?')
                ->modalDescription('This makes the request visible to every verified blood service facility and, in aggregate, to the public and to donors, and sends one notice to the eligible donors of a matching blood type. It cannot be undone: a published request that should stop being actionable is cancelled, not un-published.')
                ->authorize('publish')
                // Gone once published: the chip below replaces it. Disabled, with the reason, while it cannot be.
                ->visible(fn (): bool => (auth()->user()?->can('publish', $this->getRecord()) ?? false) && $this->getRecord()->published_at === null)
                ->disabled(fn (): bool => RequestActionReasons::publish($this->getRecord()) !== null)
                ->tooltip(fn (): ?string => RequestActionReasons::publish($this->getRecord()))
                ->action(function (): void {
                    $record = $this->getRecord();

                    try {
                        app(PublishBloodRequestAction::class)->handle(
                            $record,
                            self::actor(),
                            (int) $record->version,
                        );
                    } catch (AuthorizationException|ValidationException $exception) {
                        Notification::make()
                            ->danger()
                            ->title('Unable to publish the request')
                            ->body($exception instanceof ValidationException ? (string) collect($exception->errors())->flatten()->first() : $exception->getMessage())
                            ->send();

                        $this->refreshRequest();

                        return;
                    }

                    Notification::make()
                        ->success()
                        ->title('Request published')
                        ->body('Compatible donors are being notified, and the request is now visible across the network.')
                        ->send();

                    $this->refreshRequest();
                }),
            // Publishing is the button on the page: it opens the request network-wide. The share handoff is the icon.
            // The edit, the lookups and the cancelling sit behind the menu: side by side they ran wider than the title leaves room for.
            $this->shareAction(),
            ActionGroup::make([
                $this->editRequestAction(),
                $this->recordDonationAction(),
                // The three lookups sit together: this facility's stock, other facilities' stock, then donors.
                $this->matchingUnitsAction(),
                $this->matchingNetworkStockAction(),
                $this->matchingDonorsAction(),
                $this->cancelRequestAction(),
            ])
                ->label('More actions')
                ->icon(Heroicon::EllipsisVertical)
                ->color('gray'),
        ];
    }

    /**
     * R5.5: the hand-off lives in a modal now: the public progress link and reference
     * a facility gives its contact, beside the Facebook share.
     */
    private function shareAction(): Action
    {
        $reference = (string) $this->getRecord()->getKey();

        return ShareModalAction::forRequest(
            'share',
            route('requests.progress', ['reference' => $reference]),
            $reference,
            RequestShare::facebookUrl($reference),
            RequestShare::whyNot($this->getRecord()),
            showHandoff: $this->canShareProgress(),
        )->iconButton();
    }

    /** A private request has nothing to hand out, and another facility's patient is not this facility's to share. */
    private function canShareProgress(): bool
    {
        return $this->getRecord()->published_at !== null
            && $this->isOwn($this->getRecord())
            && (Filament::auth()->user()?->can('view', $this->getRecord()) ?? false);
    }

    /**
     * R4.2: Our Units in a new tab, on the Stored tab and narrowed to this request's blood type, to the components
     * of the slots still waiting for a unit, and to units that are not reserved. A request asking for several
     * components lists the stock of all of them together; staff narrow it with the component filter.
     */
    private function matchingUnitsAction(): Action
    {
        return Action::make('matchingUnits')
            ->label('View matching units')
            ->icon(BloodDropIcon::outline())
            ->color('gray')
            ->url(fn (): string => BloodUnitResource::getUrl('index', [
                'tab' => 'stored',
                'filters' => [
                    'blood_type' => ['value' => $this->getRecord()->blood_type.'|'.$this->getRecord()->rh_factor],
                    'component' => ['components' => $this->openComponents()],
                    'availability' => ['availability' => 'unreserved'],
                ],
            ]), shouldOpenInNewTab: true)
            // R5.2: nothing in stock can fill a paper request but the unit its donation or earmark gives it.
            ->visible(fn (): bool => BloodUnitResource::canViewAny() && $this->getRecord()->from_unverified_bsf_id === null)
            ->disabled(fn (): bool => RequestActionReasons::viewMatchingStock($this->openComponents() !== []) !== null)
            ->tooltip(fn (): ?string => RequestActionReasons::viewMatchingStock($this->openComponents() !== []));
    }

    /**
     * R7.4: Network Stock in a new tab, with this request's blood type chosen and the components of its waiting slots
     * highlighted, so staff see which facility could supply it. The page reads both from the address. Offered on the
     * facility's own request while a slot waits, and never on a paper request, which no stock can fill (R5.2).
     */
    private function matchingNetworkStockAction(): Action
    {
        return Action::make('matchingNetworkStock')
            ->label('View matching network stock')
            ->icon(Heroicon::OutlinedGlobeAlt)
            ->color('gray')
            ->url(fn (): string => NetworkStock::getUrl([
                'type' => $this->getRecord()->blood_type.'|'.$this->getRecord()->rh_factor,
                'components' => $this->openComponents(),
            ]), shouldOpenInNewTab: true)
            ->visible(fn (): bool => NetworkStock::canAccess()
                && $this->isOwn($this->getRecord())
                && $this->getRecord()->from_unverified_bsf_id === null)
            ->disabled(fn (): bool => RequestActionReasons::viewMatchingStock($this->openComponents() !== []) !== null)
            ->tooltip(fn (): ?string => RequestActionReasons::viewMatchingStock($this->openComponents() !== []));
    }

    /**
     * The components of the slots that still have no unit.
     *
     * @return list<string>
     */
    private function openComponents(): array
    {
        return $this->getRecord()->units
            ->filter(fn (BloodRequestUnit $slot): bool => $slot->status === RequestUnitStatus::Pending)
            ->map(fn (BloodRequestUnit $slot): string => (string) $slot->component)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * R4.4: the donor directory in a new tab, narrowed to this request's blood type and to donors who are
     * available now. Offered to the staff who may open the directory (blood banks), on the facility's own request and
     * on another facility's published one in Network Requests, while it still needs units: a bank asked to help can
     * look for donors of the type in its own directory.
     */
    private function matchingDonorsAction(): Action
    {
        return Action::make('matchingDonors')
            ->label('View matching donors')
            ->icon('heroicon-o-users')
            ->color('gray')
            ->url(fn (): string => DonorResource::getUrl('index', ['filters' => [
                'blood_group' => ['value' => BloodRequestDisplay::bloodType($this->getRecord())],
                'currently_available' => ['isActive' => true],
            ]]), shouldOpenInNewTab: true)
            ->visible(fn (): bool => DonorResource::canViewAny()
                && $this->getRecord()->from_unverified_bsf_id === null)
            ->disabled(fn (): bool => RequestActionReasons::viewMatchingDonors($this->getRecord()) !== null)
            ->tooltip(fn (): ?string => RequestActionReasons::viewMatchingDonors($this->getRecord()));
    }

    /**
     * R2.7, R5.1: one Edit for the physician, the patient, the blood type and the emergency flag, a form of its own. Never disabled: the
     * patient and the physician can always be corrected, and the form says why a field it holds cannot change now.
     */
    private function editRequestAction(): Action
    {
        return Action::make('editRequest')
            ->label('Edit request')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->authorize('edit')
            ->visible(fn (): bool => auth()->user()?->can('edit', $this->getRecord()) ?? false)
            ->url(fn (): string => BloodRequestResource::getUrl('edit', ['request' => $this->getRecord()->getKey()]));
    }

    /**
     * After an action: reload the request, so the status, the buttons and the details follow its new state
     * at once, and tell the slot table to do the same.
     */
    private function refreshRequest(): void
    {
        $this->getRecord()->refresh();
        $this->fillForm();
        $this->dispatch('blood-request-changed');
        $this->dispatch('timeline-changed');
    }

    /** After a slot action in the table below: the request's status and buttons may have moved. */
    #[On('blood-request-slot-changed')]
    public function onSlotChanged(): void
    {
        $this->getRecord()->refresh();
        $this->fillForm();
        $this->dispatch('timeline-changed');
    }

    /**
     * R5.1: cancel the request, which cancels every slot that can still be cancelled (each as the requesting facility's
     * cancellation, with a linked unit returned to inventory). Shown only to an administrator of the requesting facility,
     * and disabled, with the reason, once nothing is left to cancel (B92).
     */
    private function cancelRequestAction(): Action
    {
        return Action::make('cancelRequest')
            ->label('Cancel request')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Cancel this request?')
            ->modalDescription('Every slot that is not yet issued is cancelled and the request is no longer expecting units. A unit linked to a slot goes back to available inventory. Slots already issued or handed over are left as they are. This cannot be undone.')
            ->modalSubmitActionLabel('Cancel request')
            ->authorize('cancel')
            ->visible(fn (): bool => auth()->user()?->can('cancel', $this->getRecord()) ?? false)
            ->disabled(fn (): bool => RequestActionReasons::cancel($this->getRecord()) !== null)
            ->tooltip(fn (): ?string => RequestActionReasons::cancel($this->getRecord()))
            ->action(function (): void {
                try {
                    $cancelled = app(CancelBloodRequestAction::class)->handle($this->getRecord(), self::actor());
                } catch (AuthorizationException|ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Unable to cancel the request')
                        ->body($exception instanceof ValidationException ? (string) collect($exception->errors())->flatten()->first() : $exception->getMessage())
                        ->send();

                    $this->refreshRequest();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Request cancelled')
                    ->body($cancelled === 1 ? 'The one remaining slot was cancelled.' : "The {$cancelled} remaining slots were cancelled.")
                    ->send();

                $this->refreshRequest();
            });
    }

    /**
     * R4.1, R8.1: a blood bank records a donation attempt for this request from here, the wizard opening with the request already
     * the donation's target. Only on this facility's own request; shown disabled, with the reason, once the request waits for no
     * more units (the Request step could not offer it either).
     */
    private function recordDonationAction(): Action
    {
        return Action::make('recordDonation')
            ->label('Record donation attempt')
            ->icon(Heroicon::OutlinedPlus)
            ->visible(fn (): bool => DonationAttemptResource::canCreate()
                && $this->getRecord()->from_unverified_bsf_id === null
                && (int) $this->getRecord()->from_verified_bsf_id === (int) self::actor()->bsf_verified_id)
            ->disabled(fn (): bool => $this->donationBlock() !== null)
            ->tooltip(fn (): ?string => $this->donationBlock())
            ->url(fn (): string => RecordDonationAttempt::getUrl(['request' => $this->getRecord()->getKey()]));
    }

    private function donationBlock(): ?string
    {
        return app(OpenRequestFinder::class)->find(self::actor(), (string) $this->getRecord()->getKey(), null, null, null) === null
            ? 'This request is not waiting for a unit, so a donation cannot be made for it.'
            : null;
    }

    private function record(): BloodRequest
    {
        return $this->getRecord()->loadMissing([
            'fromBsfVerified',
            'fromBsfUnverified',
            'requestedBy.user',
            'publishedBy.user',
            'updatedBy.user',
            'units',
            'units.assignedBloodUnit',
        ]);
    }

    /** Another facility's request is reached from Network Requests, so the trail says so. */
    public function getBreadcrumbs(): array
    {
        $trail = $this->groupedBreadcrumbs();

        if ($this->isOwn($this->getRecord())) {
            return $trail;
        }

        $crumbs = [];

        foreach ($trail as $key => $label) {
            $key === BloodRequestResource::getUrl('index')
                ? $crumbs[BloodRequestResource::getUrl('network')] = 'Network Requests'
                : $crumbs[$key] = $label;
        }

        return $crumbs;
    }

    private function isOwn(BloodRequest $record): bool
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        return $staff !== null
            && (int) $record->from_verified_bsf_id === (int) $staff->bsf_verified_id;
    }

    /**
     * @return array<class-string>
     */
    public function getRelationManagers(): array
    {
        return [
            UnitsRelationManager::class,
            RequestBatchesRelationManager::class,
            TimelineRelationManager::class,
        ];
    }

    private static function actor(): BsfStaffAccount
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if ($staff === null) {
            throw new \LogicException('No BSF staff account is available for the current user.');
        }

        return $staff;
    }
}
