<?php

namespace App\Filament\Facility\Resources\BloodUnits\Pages;

use App\Actions\AliquotUnitAction;
use App\Actions\DiscardBloodUnitAction;
use App\Actions\ProcessComponentAction;
use App\Actions\RecordScreeningResultAction;
use App\Actions\RevealScreeningResultAction;
use App\Enums\AdditiveSolution;
use App\Enums\BloodComponent;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DerivationType;
use App\Enums\ScreeningMarker;
use App\Enums\ScreeningResult;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\AliquotBadge;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitWhenFields;
use App\Filament\Facility\Resources\BloodUnits\RelationManagers\TimelineRelationManager;
use App\Filament\Facility\Resources\BloodUnits\UnitPageLocator;
use App\Filament\Facility\Resources\DonationAttempts\DonationStageForms;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ViewDonationAttempt;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Filament\FacilityMark;
use App\Filament\Forms\ConfirmStep;
use App\Filament\Infolist\Components\UnitProgressionEntry;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\ScreeningReveal;
use App\Services\BloodUnits\BloodUnitCrossmatch;
use App\Services\BloodUnits\BloodUnitDonation;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\BloodUnits\CrossmatchPatientFinder;
use App\Services\BloodUnits\CustodyGaps;
use App\Services\BloodUnits\UnitLabel;
use App\Services\Donations\BloodRequestSlotMatcher;
use App\Support\StorageTemperatureInputs;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn as InfolistTableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ViewBloodUnit extends ViewRecord
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = BloodUnitResource::class;

    public function getHeading(): string
    {
        $unit = $this->getRecord();
        $bloodType = $unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-');
        $component = BloodComponent::tryFrom((string) $unit->component)?->getLabel() ?? (string) $unit->component;

        return $bloodType.' · '.$component;
    }

    public function getSubheading(): string
    {
        return __('Expires').' '.$this->getRecord()->expiration->format('M j, Y g:i A');
    }

    /** @var array<string, DonationAttempt|null> */
    private array $attempts = [];

    /**
     * R4.2.8: a unit past its expiration is settled the moment its page is
     * opened, so what the page shows - and what its actions allow - is the real
     * state, not whatever the last sweep left.
     */
    public function mount(int|string $record): void
    {
        try {
            parent::mount($record);
        } catch (ModelNotFoundException|HttpException $exception) {
            // The unit was handed over (or sent out) since the page was opened: a refresh goes to where it is now.
            app(UnitPageLocator::class)->followOrFail((string) $record, UnitPageLocator::HELD, $exception);
        }

        // B79: the unit's whole donation, so a quarantined unit past its donation's expiry is held for discard here too.
        app(BloodUnitExpiry::class)->settleDonation($this->getRecord());
    }

    /** The donation attempt this unit came from, if the viewer may see it. */
    private function donationAttempt(BloodUnit $unit): ?DonationAttempt
    {
        return $this->attempts[$unit->getKey()] ??= app(BloodUnitDonation::class)->attemptFor($unit, Filament::auth()->user());
    }

    public function infolist(Schema $schema): Schema
    {
        $record = $this->getRecord()->loadMissing([
            'keptBy',
            'sourceBsf',
            'destinationBsf',
            'requestUnit.request',
            'parent',
        ]);

        return $schema
            ->record($record)
            ->components([
                Tabs::make('Blood unit')
                    // ->contained(false)
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Overview')
                            ->icon(Heroicon::OutlinedClipboardDocumentList)
                            ->schema([
                                // R4.2.11: where the unit stands on its way to a patient, from this facility's own history of it.
                                Section::make('Progression')
                                    ->description('Follow this unit from collection to issue.')
                                    ->hiddenLabel()
                                    ->schema([
                                        UnitProgressionEntry::make('unit_progression')
                                            ->hiddenLabel()
                                            ->columnSpanFull(),
                                    ]),
                                Section::make('Overview')
                                    ->description('Core details about this blood unit.')
                                    ->icon(Heroicon::OutlinedInformationCircle)
                                    ->afterHeader([
                                        // R4.2.3: an aliquot is marked as one, here and not only under Derived units.
                                        AliquotBadge::make(),
                                        // R4.2.2: a stored unit that is spoken for reads Reserved here as on the list; its status is still STORED.
                                        TextEntry::make('status')
                                            ->hiddenLabel()
                                            ->badge()
                                            ->state(fn (BloodUnit $record): BloodUnitStatus|string => $record->isListedReserved() ? 'Reserved' : $record->status)
                                            ->color(fn (BloodUnit $record): string => $record->isListedReserved() ? 'info' : $record->status->getColor())
                                            ->icon(fn (BloodUnit $record): Heroicon => $record->status->getIcon()),
                                    ])
                                    ->columns(2)
                                    ->schema([
                                        TextEntry::make('type')
                                            ->label('Blood type')
                                            ->state(fn (BloodUnit $record): string => $record->type.($record->rh_factor === 'POSITIVE' ? '+' : '-')),
                                        TextEntry::make('component')
                                            ->label('Component')
                                            ->state(fn (BloodUnit $record): string => BloodComponent::tryFrom((string) $record->component)?->getLabel() ?? (string) $record->component),
                                        TextEntry::make('serial_number')
                                            ->label('Unit ID')
                                            ->copyable()
                                            ->icon(Heroicon::OutlinedSquare2Stack)
                                            ->iconPosition(IconPosition::After)
                                            ->columnSpanFull(),
                                        TextEntry::make('volume')
                                            ->label('Volume')
                                            ->weight(FontWeight::SemiBold)
                                            ->state(fn (BloodUnit $record): string => $record->current_approx_volume_ml === $record->max_approx_volume_ml
                                                ? $record->current_approx_volume_ml.' mL'
                                                : $record->current_approx_volume_ml.' mL of '.$record->max_approx_volume_ml.' mL'),
                                        TextEntry::make('expiration')
                                            ->label('Expires')
                                            ->state(fn (BloodUnit $record): string => $record->expiration->format('M j, Y g:i A').($record->expiryNotice() === null ? '' : ' · '.$record->expiryNotice()))
                                            ->color(fn (BloodUnit $record): ?string => $record->expiryColor()),
                                        TextEntry::make('anticoagulant')
                                            ->label('Anticoagulant')
                                            ->state(fn (BloodUnit $record): string => str_replace('_', '-', (string) $record->anticoagulant)),
                                        TextEntry::make('storage_temperature')
                                            ->label('Stored at')
                                            ->state(fn (BloodUnit $record): string => $record->min_temp_c.' to '.$record->max_temp_c.' °C'),
                                        TextEntry::make('additive_solution')
                                            ->label('Additive solution')
                                            ->state(fn (BloodUnit $record): ?string => $record->additive_solution === null
                                                ? null
                                                : AdditiveSolution::from($record->additive_solution)->getLabel())
                                            ->placeholder('Not recorded')
                                            ->visible(fn (BloodUnit $record): bool => (string) $record->component === BloodComponent::PackedRbc->value),
                                        // R4.2.8: a warning, not a block: whether to still use a unit that expires today
                                        // is the facility's call.
                                        Text::make('This unit expires later today. Whether to still use it is the facility\'s decision; the issue confirmation repeats this.')
                                            ->color('warning')
                                            ->columnSpanFull()
                                            ->visible(fn (BloodUnit $record): bool => app(BloodUnitExpiry::class)->expiresToday($record)),
                                        Text::make('This unit is past its expiration and is held for discard.')
                                            ->color('danger')
                                            ->columnSpanFull()
                                            ->visible(fn (BloodUnit $record): bool => $record->status === BloodUnitStatus::ToDiscard
                                                && $record->expiration !== null
                                                && $record->expiration->isPast()),
                                        // B167: a component does not take the result; it is recorded on the whole-blood unit it came from.
                                        Text::make('This donation\'s screening result is recorded on the whole-blood unit it came from.')
                                            ->color('gray')
                                            ->columnSpanFull()
                                            ->visible(fn (BloodUnit $record): bool => $record->parent_id !== null
                                                && $record->status === BloodUnitStatus::Quarantined),
                                        // R4.2.1/R4.2.2: from the page a PROCESSING unit otherwise looks simply stuck.
                                        Text::make('This unit was collected for immediate processing, so it takes no screening result of its own. Recording the processing closes it and lists the components it produced; each component then waits for the one screening result that covers the donation.')
                                            ->color('gray')
                                            ->columnSpanFull()
                                            ->visible(fn (BloodUnit $record): bool => $record->status === BloodUnitStatus::Processing),
                                    ]),
                                Section::make('Storage')
                                    ->description('Current location and ownership.')
                                    ->icon(Heroicon::OutlinedArchiveBox)
                                    ->columns(2)
                                    ->schema([
                                        TextEntry::make('keptBy.display_name')->label('Held by')->formatStateUsing(FacilityMark::cell('keptBy')),
                                        TextEntry::make('reserved_for')
                                            ->label('Reserved for')
                                            ->state(fn (BloodUnit $record): string => match (true) {
                                                $record->destinationBsf !== null => (string) $record->destinationBsf->full_name,
                                                $record->requestUnit !== null => 'A blood request',
                                                default => 'Not reserved',
                                            })
                                            // Reserved to send: the facility it is for opens the batch it is in. Reserved with this
                                            // facility's own request (no batch) it reads as before, and the Request row opens that.
                                            ->url(fn (BloodUnit $record): ?string => $this->outboundBatch($record) !== null
                                                ? OutboundBatchResource::getUrl('view', ['record' => $this->outboundBatch($record)])
                                                : null)
                                            ->color(fn (BloodUnit $record): ?string => $this->outboundBatch($record) !== null ? 'primary' : null)
                                            ->tooltip(fn (BloodUnit $record): ?string => ($batch = $this->outboundBatch($record)) !== null ? 'Open batch '.$batch->reference() : null),
                                        // R4.2.10: the batch the unit is in, which opens for the facility that holds the unit.
                                        TextEntry::make('batch_reference')
                                            ->label('Batch')
                                            ->state(fn (BloodUnit $record): ?string => $record->batch?->reference())
                                            ->url(fn (BloodUnit $record): ?string => $record->batch !== null
                                                ? OutboundBatchResource::getUrl('view', ['record' => $record->batch])
                                                : null)
                                            ->color('primary')
                                            ->visible(fn (BloodUnit $record): bool => $record->batch_id !== null),
                                        // The request itself opens only for the facility that made it; to anyone else it is a reference.
                                        TextEntry::make('request')
                                            ->label('Request')
                                            ->state(fn (BloodUnit $record): ?string => $record->requestUnit?->blood_request_id)
                                            ->copyable()
                                            ->icon(Heroicon::OutlinedSquare2Stack)
                                            ->iconPosition(IconPosition::After)
                                            ->url(fn (BloodUnit $record): ?string => $this->ownRequest($record) !== null
                                                ? BloodRequestResource::getUrl('view', ['record' => $this->ownRequest($record)])
                                                : null)
                                            ->visible(fn (BloodUnit $record): bool => $record->requestUnit !== null),
                                        // R4.2.5: whether the unit has been crossmatched against the request it is linked to.
                                        TextEntry::make('crossmatch')
                                            ->label('Crossmatch')
                                            ->state(fn (BloodUnit $record): string => $this->crossmatchState($record))
                                            ->badge()
                                            ->color(fn (BloodUnit $record): string => match ($this->crossmatchState($record)) {
                                                'Compatible' => 'success',
                                                'Incompatible' => 'danger',
                                                default => 'gray',
                                            })
                                            ->visible(fn (BloodUnit $record): bool => $record->requestUnit !== null),
                                    ]),
                            ]),
                        Tab::make('Key metadata')
                            ->icon(Heroicon::OutlinedTag)
                            ->schema([
                                Section::make('Key metadata')
                                    ->description('Identification and product information.')
                                    ->icon(Heroicon::OutlinedTag)
                                    ->columns(2)
                                    ->schema([
                                        TextEntry::make('external_din')
                                            ->label('DIN')
                                            ->copyable()
                                            ->icon(Heroicon::OutlinedSquare2Stack)
                                            ->iconPosition(IconPosition::After)
                                            ->placeholder('Not recorded'),
                                        TextEntry::make('external_product_code')
                                            ->label('Product code')
                                            ->copyable()
                                            ->icon(Heroicon::OutlinedSquare2Stack)
                                            ->iconPosition(IconPosition::After)
                                            ->placeholder('Not recorded'),
                                        TextEntry::make('sourceBsf.full_name')
                                            ->label('Source facility')
                                            ->placeholder('Not recorded'),
                                        TextEntry::make('donor_name')
                                            ->label('Donor')
                                            ->state(fn (BloodUnit $record): ?string => $this->donationAttempt($record)?->donor?->profile?->full_name)
                                            ->placeholder('No donor on record')
                                            ->visible(fn (BloodUnit $record): bool => $record->donor_id === null || $this->donationAttempt($record) !== null),
                                        TextEntry::make('collection')->label('Collected')->moment(),
                                        // Only for a unit that arrived with its own label (R4.2.9).
                                        TextEntry::make('external_serial_number')
                                            ->label('Outside serial number')
                                            ->copyable()
                                            ->icon(Heroicon::OutlinedSquare2Stack)
                                            ->iconPosition(IconPosition::After)
                                            ->columnSpanFull()
                                            ->visible(fn (BloodUnit $record): bool => filled($record->external_serial_number)),
                                        TextEntry::make('donation_attempt')
                                            ->label('Donation attempt')
                                            ->state('Open the donation attempt')
                                            ->url(fn (BloodUnit $record): ?string => ($attempt = $this->donationAttempt($record)) !== null
                                                ? ViewDonationAttempt::getUrl(['record' => $attempt])
                                                : null)
                                            ->visible(fn (BloodUnit $record): bool => $this->donationAttempt($record) !== null),
                                    ]),
                            ]),
                        Tab::make('Screening')
                            ->icon(Heroicon::OutlinedShieldCheck)
                            ->schema([
                                Section::make('Screening')
                                    ->description('Screening results and recording details for this blood unit.')
                                    ->columns(2)
                                    ->schema([
                                        Text::make('This unit has not been screened yet.')
                                            ->color('gray')
                                            ->columnSpanFull()
                                            ->visible(fn (BloodUnit $record): bool => ! $this->hasScreening($record)),
                                        // B76: passed or failed, never the markers; an administrator of the recording bank reveals them.
                                        TextEntry::make('screening_result')
                                            ->label('Result')
                                            ->badge()
                                            ->state(fn (BloodUnit $record): ?ScreeningResult => $record->screeningResult())
                                            ->visible(fn (BloodUnit $record): bool => $this->hasScreening($record)),
                                        TextEntry::make('final_screened_at')
                                            ->label('Screened at')
                                            ->moment()
                                            ->visible(fn (BloodUnit $record): bool => $record->final_screened_at !== null),
                                        TextEntry::make('final_screened_by')
                                            ->label('Screened by')
                                            ->visible(fn (BloodUnit $record): bool => filled($record->final_screened_by)),
                                        Fieldset::make('Markers')
                                            ->hiddenLabel()
                                            ->columnSpanFull()
                                            ->columns(5)
                                            ->visible(fn (BloodUnit $record): bool => $this->screeningRevealed($record))
                                            ->schema(collect([
                                                'malaria' => 'Malaria',
                                                'syphilis_tpha' => 'Syphilis (TPHA)',
                                                'hbsag' => 'HBsAg',
                                                'hiv_ag_ab' => 'HIV 1&2 Ag/Ab',
                                                'anti_hcv' => 'Anti-HCV',
                                            ])->map(fn (string $label, string $column): TextEntry => TextEntry::make($column)
                                                ->label($label)
                                                ->badge()
                                                ->state(fn (BloodUnit $record): string => match ($record->{$column}) {
                                                    true => 'Reactive',
                                                    false => 'Non-reactive',
                                                    default => 'Not recorded',
                                                })
                                                ->color(fn (BloodUnit $record): string => match ($record->{$column}) {
                                                    true => 'danger',
                                                    false => 'success',
                                                    default => 'gray',
                                                }))->values()->all()),
                                    ]),

                            ]),
                        Tab::make('Derived units')
                            ->icon(Heroicon::OutlinedSquare3Stack3d)
                            ->visible(fn (BloodUnit $record): bool => $record->parent_id !== null || $this->producedUnits($record)->isNotEmpty())
                            ->schema([
                                // Only for a unit made from another, or one that was made into others.
                                Section::make('Derived units')
                                    ->description('The source unit and any blood units made from this one.')
                                    ->columns(2)
                                    ->visible(fn (BloodUnit $record): bool => $record->parent_id !== null || $this->producedUnits($record)->isNotEmpty())
                                    ->schema([
                                        // Each serial number opens the unit when this facility may see it.
                                        TextEntry::make('derived_from')
                                            ->label('Made from')
                                            ->state(fn (BloodUnit $record): ?string => $record->parent_id)
                                            ->url(fn (BloodUnit $record): ?string => $this->unitUrl($record->parent_id))
                                            ->color('primary')
                                            ->weight(FontWeight::Medium)
                                            ->visible(fn (BloodUnit $record): bool => $record->parent_id !== null),
                                        TextEntry::make('derivation')
                                            ->label('How it was made')
                                            ->state(fn (BloodUnit $record): ?string => $record->derivation_type?->getLabel())
                                            ->badge()
                                            ->visible(fn (BloodUnit $record): bool => $record->derivation_type !== null),
                                        // The collection the whole family traces back to, when that is not simply the parent.
                                        TextEntry::make('original')
                                            ->label('Original collection')
                                            ->state(fn (BloodUnit $record): ?string => $record->root_id)
                                            ->url(fn (BloodUnit $record): ?string => $this->unitUrl($record->root_id))
                                            ->color('primary')
                                            ->weight(FontWeight::Medium)
                                            ->columnSpanFull()
                                            ->visible(fn (BloodUnit $record): bool => $record->parent_id !== null && $record->root_id !== null && $record->root_id !== $record->parent_id),
                                        RepeatableEntry::make('produced')
                                            ->label('Units made from this one')
                                            ->state(fn (BloodUnit $record) => $this->producedUnits($record))
                                            ->table([
                                                InfolistTableColumn::make('Serial number'),
                                                InfolistTableColumn::make('Component'),
                                                InfolistTableColumn::make('Status'),
                                            ])
                                            ->schema([
                                                TextEntry::make('serial_number')
                                                    ->url(fn (BloodUnit $record): ?string => $this->unitUrl($record->serial_number))
                                                    ->color('primary')
                                                    ->weight(FontWeight::Medium),
                                                TextEntry::make('component')
                                                    ->state(fn (BloodUnit $record): string => BloodComponent::tryFrom((string) $record->component)?->getLabel() ?? (string) $record->component)
                                                    ->badge(),
                                                TextEntry::make('status')->badge(),
                                            ])
                                            ->columnSpanFull()
                                            ->visible(fn (BloodUnit $record): bool => $this->producedUnits($record)->isNotEmpty()),
                                    ]),

                            ]),
                        Tab::make('History')
                            ->icon(Heroicon::OutlinedClock)
                            ->schema([
                                // R7.4: a unit that left and came back has a gap in this facility's timeline; say where.
                                Section::make('Out of this facility\'s custody')
                                    ->description('When the unit was not this facility\'s to account for, and so is not in the timeline.')
                                    ->visible(fn (BloodUnit $record): bool => app(CustodyGaps::class)->forFacility($record->serial_number, $record->kept_by_verified_bsf) !== [])
                                    ->schema([
                                        TextEntry::make('gaps')
                                            ->hiddenLabel()
                                            ->state(fn (BloodUnit $record): array => app(CustodyGaps::class)->lines($record->serial_number, $record->kept_by_verified_bsf))
                                            ->listWithLineBreaks(),
                                    ]),

                                $this->getRelationManagersContentComponent(),
                            ]),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getInfolistContentComponent(),
        ]);
    }

    /** The batch this unit is in, when this facility is its sender (the only one that opens), else null. */
    private function outboundBatch(BloodUnit $unit): ?BloodBatch
    {
        $batch = $unit->batch;

        return $batch !== null && (int) $batch->from_verified_bsf_id === (int) Filament::getTenant()?->getKey() ? $batch : null;
    }

    /** The request this unit is reserved for, when it is one this facility made (the only one that opens). */
    private function ownRequest(BloodUnit $unit): ?BloodRequest
    {
        $request = $unit->requestUnit?->request;

        return $request !== null && (int) $request->from_verified_bsf_id === (int) Filament::getTenant()?->getKey()
            ? $request
            : null;
    }

    /** The result on file for the unit and the request it is linked to: Compatible, Incompatible, or Not crossmatched. */
    private function crossmatchState(BloodUnit $unit): string
    {
        $requestId = $unit->request_id ?? $unit->requestUnit?->blood_request_id;
        $crossmatch = app(BloodUnitCrossmatch::class);

        return match (true) {
            $requestId !== null && $crossmatch->hasPassed($unit, (string) $requestId) => 'Compatible',
            $requestId !== null && $crossmatch->hasFailed($unit, (string) $requestId) => 'Incompatible',
            default => 'Not crossmatched',
        };
    }

    /** A unit whose donation has a screening result. */
    private function hasScreening(BloodUnit $unit): bool
    {
        return $unit->screeningResult() !== null;
    }

    /**
     * B76: whether the viewer, an administrator of the recording blood bank, has revealed this donation's markers
     * within the last 15 minutes. Nobody else ever has one.
     */
    private function screeningRevealed(BloodUnit $unit): bool
    {
        $attempt = $this->donationAttempt($unit);

        return $attempt !== null && ScreeningReveal::isActiveFor($attempt, self::actor());
    }

    private function canRevealScreening(): bool
    {
        $unit = $this->getRecord();
        $attempt = $this->donationAttempt($unit);

        return $attempt !== null
            && $this->hasScreening($unit)
            && (Filament::auth()->user()?->can('revealScreening', $attempt) ?? false)
            && ! $this->screeningRevealed($unit);
    }

    /**
     * R4.2.4, B76: shows the five markers of this unit's donation for 15 minutes, after a reason. Only an administrator
     * of the blood bank that recorded the donation is offered it; the action refuses anyone else.
     */
    private function buildRevealScreeningAction(): Action
    {
        return Action::make('revealScreening')
            ->label('Reveal screening result')
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->modalHeading('Reveal the screening result?')
            ->modalDescription('The five markers are shown for '.ScreeningReveal::WINDOW_MINUTES.' minutes. Your reason is kept in the donation\'s log, which this blood bank\'s staff can read.')
            ->modalSubmitActionLabel('Reveal')
            ->rateLimit(10)
            ->schema([
                Textarea::make('reason')
                    ->label('Reason')
                    ->rows(3)
                    ->maxLength(2000)
                    ->required(),
            ])
            ->authorize('revealScreening')
            ->visible(fn (): bool => $this->canRevealScreening())
            ->action(function (array $data, Action $action): void {
                try {
                    app(RevealScreeningResultAction::class)->handle($this->donationAttempt($this->getRecord()), $data, self::actor());
                } catch (ValidationException $exception) {
                    $this->refuse($action, $exception, 'The screening result could not be revealed.');

                    return;
                } catch (AuthorizationException $exception) {
                    Notification::make()->danger()->title('Not allowed')->body($exception->getMessage())->send();
                    $action->halt();

                    return;
                }

                Notification::make()->success()->title('Screening result revealed')->body('Shown for '.ScreeningReveal::WINDOW_MINUTES.' minutes.')->send();

                $this->refreshUnit();
            });
    }

    /**
     * The units made from this one that this facility holds.
     *
     * @return Collection<int, BloodUnit>
     */
    private function producedUnits(BloodUnit $unit): Collection
    {
        return BloodUnit::query()
            ->visibleTo(Filament::getTenant()?->getKey())
            ->where('parent_id', $unit->serial_number)
            ->orderBy('serial_number')
            ->get()
            // Packed RBC, then platelets, then fresh frozen plasma (the order of BloodComponent); the serial
            // number order above keeps units of one component together and steady.
            ->sortBy(fn (BloodUnit $child): int => array_search((string) $child->component, array_column(BloodComponent::cases(), 'value'), true))
            ->values();
    }

    /** The unit's page when this facility may open it, otherwise nothing. */
    private function unitUrl(?string $serial): ?string
    {
        $unit = $serial === null ? null : BloodUnit::query()->find($serial);

        return $unit !== null && (Filament::auth()->user()?->can('view', $unit) ?? false)
            ? BloodUnitResource::getUrl('view', ['record' => $unit])
            : null;
    }

    /**
     * R4.2.2 through R4.2.8. R4.2.7's receiving side is not here — a facility
     * cannot see a unit it does not hold yet (R7.4), so confirming receipt lives
     * on the Inbound tab of the Our Units page.
     *
     * Arranged by state rather than by requirement. A STORED unit that is both
     * linked to a request slot and earmarked for transfer passes seven of the
     * gates below at once, so showing every one of them flat is what makes this
     * page unreadable in the state it spends most of its life in. Instead:
     *
     *  - the action that LEAVES the current status is promoted to the top
     *    level, so the next step is the obvious one;
     *  - the Print label group comes next, and the remaining regular stock
     *    handling sits last in a "Manage" group (the triple dot).
     *
     * Every action keeps its own `visible()` predicate and NONE is ever left out
     * of the tree conditionally: Filament v5 cannot resolve an action that is
     * absent at all, so conditionally omitting one breaks every
     * `assertActionHidden()` written against it (see BloodDriveResourceTest,
     * which had to fall back to asserting on rendered text for that reason). An
     * ActionGroup hides itself when all of its children are hidden, so an empty
     * group renders nothing rather than an empty menu.
     *
     * @return array<Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        $promoted = $this->promotedAction();

        // The promoted button is the one plain button left of the two icon
        // groups, so its colour is what tells staff the next step apart from
        // everything behind the menus. Primary while it is on offer, gray
        // once its own gate closes — a gate that can close after promotion,
        // because `promotedAction()` decides from the status alone while each
        // action's `visible()` decides from the status AND its own conditions.
        // Declared per action already, but set here too so the promoted
        // instance cannot disagree with its own visibility.
        $promoted?->color(fn (): string => $promoted->isVisible() ? 'primary' : 'gray');

        return array_values(array_filter([
            $promoted,
            // R8.2: the two labels sit together, each its own entry.
            ActionGroup::make([$this->buildPrintLabelAction(full: true), $this->buildPrintLabelAction(full: false)])
                ->label('Print label')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray'),
            ActionGroup::make($this->regularActions($promoted?->getName()))
                ->label('Manage')
                ->icon(Heroicon::OutlinedEllipsisVertical)
                ->color('gray'),
        ]));
    }

    /**
     * The one action that leaves the unit's current status, promoted to the top
     * level. Which action that is per status is the consolidated table's
     * question, not this method's — each action still carries its own
     * `visible()` predicate, and the recording action remains the enforcement
     * point. This only decides which surviving button gets the plain treatment.
     *
     * Null is a real answer, not a gap: an unallocated STORED unit has no next
     * step, because it is ordinary inventory waiting to be earmarked or matched,
     * and DISCARDED is terminal with its correction already refused by R4.2.8.
     */
    private function promotedAction(): ?Action
    {
        return match ($this->getRecord()->status) {
            // R4.2.1: processing was chosen at collection, so this is the only
            // step left and the unit is otherwise inert.
            BloodUnitStatus::Processing => $this->buildProcessComponentsAction(),

            // R4.2.2/R4.2.4: a quarantined unit is waiting on the shared donation
            // result, and a terminal root still takes its own traceability-only
            // result row.
            BloodUnitStatus::Quarantined,
            BloodUnitStatus::ProcessedToComponent => $this->buildRecordScreeningAction(),

            // R4.2.5: a unit linked to this facility's own request is crossmatched first. Issuing is the request's (Issue
            // units, on its Units requested tab), and so is releasing a unit from it; the courier handoff is the batch's (R4.2.10).
            BloodUnitStatus::Stored => $this->needsCrossmatch() ? $this->buildRecordCrossmatchAction() : null,

            // R4.2.8: the conclusion has been reached; only the disposal is left.
            BloodUnitStatus::ToDiscard => $this->buildConfirmDiscardAction(),

            // DISCARDED is terminal. TRANSFERRED_OUT_OF_SYS is not, but it
            // re-enters through the receiving facility (R4.2.7), which has its
            // own page — there is nothing for the sender to do here.
            default => null,
        };
    }

    /**
     * Every action except the promoted one, in lifecycle order. The promoted
     * action is filtered out by name rather than left in the group as well, so
     * it is registered exactly once.
     *
     * @return list<Action>
     */
    private function regularActions(?string $promotedName): array
    {
        return array_values(array_filter(
            [
                $this->buildProcessComponentsAction(),
                $this->buildRecordScreeningAction(),
                $this->buildRevealScreeningAction(),
                $this->buildRecordCrossmatchAction(),
                $this->buildAliquotAction(),
                $this->buildConfirmDiscardAction(),
                $this->buildGoToRequestAction(),
                $this->buildGoToBatchAction(),
            ],
            fn (Action $action): bool => $action->getName() !== $promotedName,
        ));
    }

    /**
     * What a processing line says about when its component expires, with the browser condition that
     * shows it (`{line}` stands for the line's number).
     *
     * @return list<array{days: int, visibleJs: string}>
     */
    private function expiryNotes(): array
    {
        $anticoagulant = (string) $this->getRecord()->anticoagulant;
        $withAdditive = collect(AdditiveSolution::cases())->filter(fn (AdditiveSolution $additive): bool => $additive->shelfLifeDays() !== null);

        return [
            [
                'days' => BloodComponent::PackedRbc->shelfLifeDays($anticoagulant, AdditiveSolution::Sagm->value),
                'visibleJs' => "\$get('component_{line}') === 'PACKED_RBC' && ".Js::from($withAdditive->pluck('value')->all()).".includes(\$get('additive_solution_{line}'))",
            ],
            [
                'days' => BloodComponent::PackedRbc->shelfLifeDays($anticoagulant, AdditiveSolution::None->value),
                'visibleJs' => "\$get('component_{line}') === 'PACKED_RBC' && \$get('additive_solution_{line}') === 'NONE'",
            ],
            [
                'days' => BloodComponent::Platelets->shelfLifeDays($anticoagulant),
                'visibleJs' => "\$get('component_{line}') === 'PLATELETS'",
            ],
            [
                'days' => BloodComponent::FreshFrozenPlasma->shelfLifeDays($anticoagulant),
                'visibleJs' => "\$get('component_{line}') === 'FRESH_FROZEN_PLASMA'",
            ],
        ];
    }

    /**
     * R4.2.2: the components a blood request still has open slots for, in the order the form lists them. They are what
     * the form opens on, so the usual case needs no clicking; staff can remove or add lines. Empty for a donation
     * that is not toward a request.
     *
     * @return list<string>
     */
    private function seededComponents(): array
    {
        $unit = $this->getRecord();
        $request = $unit->request_id !== null ? BloodRequest::query()->find($unit->request_id) : null;

        if ($request === null) {
            return [];
        }

        $open = app(BloodRequestSlotMatcher::class)->collectionOptions($request)->openSlotsByComponent;

        return array_values(array_filter(
            BloodComponent::yieldableValues(),
            fn (string $component): bool => ($open[$component] ?? 0) > 0,
        ));
    }

    /**
     * R4.2.2: what becomes of the component a processing line produces, said under the line and shown in the browser
     * by the component the line holds, so changing the line changes the note with nothing sent. For a donation toward
     * a blood request it says whether an open slot of the request still waits for that component (the unit will fill
     * it) or none does (it will be stored); for one made for another facility, that it is set aside for it. A
     * donation for this facility's own stock has nothing to say. The server decides when the processing is saved, and
     * a slot may have been filled by then.
     *
     * @return array<Text>
     */
    private function destinationNotes(int $line): array
    {
        $unit = $this->getRecord();
        $request = $unit->request_id !== null ? BloodRequest::query()->find($unit->request_id) : null;
        $facility = $request === null && $unit->destination_bsf_id !== null ? $unit->destinationBsf?->full_name : null;

        if ($request === null && $facility === null) {
            return [];
        }

        $open = $request === null ? [] : app(BloodRequestSlotMatcher::class)->collectionOptions($request)->openSlotsByComponent;

        return collect(BloodComponent::yieldableValues())
            ->map(function (string $value) use ($line, $request, $facility, $open): Text {
                $slots = $open[$value] ?? 0;

                [$content, $color, $icon] = match (true) {
                    $request !== null && $slots > 0 => ['Reserved for the request: it will fill one of the '.$slots.' open slot'.($slots === 1 ? '' : 's').' for it, if still open when saved.', 'success', 'heroicon-m-check-circle'],
                    $request !== null => ['Stored: no open slot of the request wants this component.', 'gray', 'heroicon-m-archive-box'],
                    default => ['Reserved for '.$facility.'.', 'info', 'heroicon-m-arrows-right-left'],
                };

                return Text::make('destination_note_'.$line.'_'.$value)
                    ->content($content)
                    ->color($color)
                    ->icon($icon)
                    ->visibleJs("\$get('component_{$line}') === '{$value}'")
                    ->columnSpanFull();
            })
            ->all();
    }

    /**
     * R4.2.2: the Record processing form. Three fixed lines (packed RBC, platelets, fresh frozen plasma, at
     * most once each) shown and hidden in the browser by `lines`, so adding, removing and the choices each
     * line offers never leave the page; only the submit goes to the server.
     */
    private function buildProcessComponentsAction(): Action
    {
        $values = BloodComponent::yieldableValues();
        // R4.2.2: a donation toward a blood request opens on a line for each component the request still needs.
        $seed = $this->seededComponents();
        $last = count($values);
        $order = Js::from($values);
        // The usual volume of each component, for the browser to start and restart a line's volume from.
        $usual = Js::from(collect($values)->mapWithKeys(fn (string $value): array => [$value => BloodComponent::from($value)->defaultVolumeMl()])->all());
        // The storage range of each component, for the browser to start and restart a line's temperatures from.
        $ranges = Js::from(collect($values)->mapWithKeys(fn (string $value): array => [$value => BloodComponent::from($value)->storageRangeC()])->all());

        $lines = [];

        foreach (range(1, $last) as $line) {
            // The component this line starts on: one the request still needs, or else the usual order.
            $start = $seed[$line - 1] ?? $values[$line - 1];

            $lines[] = Section::make()
                ->columns(2)
                ->visibleJs("\$get('lines') >= {$line}")
                ->schema([
                    // The other visible lines' components are hidden from this line's choices.
                    Select::make('component_'.$line)
                        ->label('Component')
                        ->options(BloodComponent::yieldableOptions())
                        ->default($start)
                        ->selectablePlaceholder(false)
                        ->native()
                        // A different component means a different usual bag size and storage range: the volume and
                        // the temperatures start again from it, replacing anything typed (in the browser).
                        ->afterStateUpdatedJs("const usual = {$usual}; const ranges = {$ranges}; if (usual[\$state] !== undefined) { \$set('volume_{$line}', usual[\$state]); \$set('min_temp_c_{$line}', ranges[\$state][0]); \$set('max_temp_c_{$line}', ranges[\$state][1]) }")
                        ->extraInputAttributes([
                            // Kept in step by the browser alone: re-applied when a line changes or goes, and
                            // again if a re-render puts a hidden option back.
                            'x-init' => "\$el.applyTaken = () => { const taken = [1, 2, 3].filter((i) => i !== {$line} && i <= \$get('lines')).map((i) => \$get('component_' + i)); [...\$el.options].forEach((option) => { const off = taken.includes(option.value); if (option.hidden !== off) option.hidden = off; if (option.disabled !== off) option.disabled = off }) }; \$el.applyTaken(); new MutationObserver(() => \$el.applyTaken()).observe(\$el, { childList: true, subtree: true, attributes: true, attributeFilter: ['hidden', 'disabled'] })",
                            'x-effect' => '$el.applyTaken?.()',
                        ]),
                    // Checked by the browser when the form is submitted, and only while the line is showing.
                    TextInput::make('volume_'.$line)
                        ->label('Volume (mL)')
                        ->default(BloodComponent::from($start)->defaultVolumeMl())
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(1000)
                        ->extraInputAttributes(['x-bind:required' => "\$get('lines') >= {$line}"]),
                    // The component's storage range; staff may narrow it, never leave it, and the minimum may not
                    // be above the maximum. Checked by the browser as the box is left, and again by the action.
                    TextInput::make('min_temp_c_'.$line)
                        ->label('Min temp (°C)')
                        ->default(BloodComponent::from($start)->storageRangeC()[0])
                        ->numeric()
                        ->integer()
                        ->extraInputAttributes([
                            'x-bind:required' => "\$get('lines') >= {$line}",
                            ...StorageTemperatureInputs::attributes('min_temp_c', line: (string) $line),
                        ]),
                    TextInput::make('max_temp_c_'.$line)
                        ->label('Max temp (°C)')
                        ->default(BloodComponent::from($start)->storageRangeC()[1])
                        ->numeric()
                        ->integer()
                        ->extraInputAttributes([
                            'x-bind:required' => "\$get('lines') >= {$line}",
                            ...StorageTemperatureInputs::attributes('max_temp_c', line: (string) $line),
                        ]),
                    // Packed RBC only: the solution the red cells are kept in decides how long they last.
                    Select::make('additive_solution_'.$line)
                        ->label('Additive solution')
                        ->options(AdditiveSolution::options())
                        ->default(AdditiveSolution::None->value)
                        ->selectablePlaceholder(false)
                        ->native()
                        ->visibleJs("\$get('component_{$line}') === 'PACKED_RBC'"),
                    // Where this component will go: a slot of the request, the facility it is for, or stock.
                    ...$this->destinationNotes($line),
                    // The expiry is not typed: the collection time plus the component's shelf life, which for
                    // packed RBC follows its additive solution, or the anticoagulant when it has none.
                    ...collect($this->expiryNotes())->map(fn (array $note, int $index): Text => Text::make('expiry_note_'.$line.'_'.$index)
                        ->content('This component will expire '.$note['days'].' days after its collection time.')
                        ->visibleJs(str_replace('{line}', (string) $line, $note['visibleJs']))
                        ->columnSpanFull())->all(),
                    // The lines after this one move up into its place.
                    Actions::make([
                        Action::make('removeComponent'.$line)
                            ->label('Remove')
                            ->icon('heroicon-o-trash')
                            ->color('danger')
                            ->link()
                            ->actionJs("const lines = \$get('lines'); for (let i = {$line}; i < lines; i++) { \$set('component_' + i, \$get('component_' + (i + 1))); \$set('volume_' + i, \$get('volume_' + (i + 1))); \$set('min_temp_c_' + i, \$get('min_temp_c_' + (i + 1))); \$set('max_temp_c_' + i, \$get('max_temp_c_' + (i + 1))); \$set('additive_solution_' + i, \$get('additive_solution_' + (i + 1))) } \$set('lines', lines - 1)"),
                    ])->columnSpanFull(),
                ]);
        }

        return Action::make('processComponents')
            ->label('Record processing')
            ->icon('heroicon-o-beaker')
            ->color('gray')
            ->modalHeading('Record component processing')
            ->modalDescription('This closes the whole-blood unit: it becomes terminal and never moves again. Every component listed becomes its own tracked unit, waiting on the one screening result that covers the whole donation. Listing nothing is a valid outcome — the donation simply yielded no components.')
            ->steps([
                Step::make('Components')->schema([
                    Text::make('One line per component produced, at most one of each. Whole blood is not among them — it is the source, never a product.')
                        ->color('gray'),
                    Hidden::make('lines')->default(max(1, count($seed))),
                    ...$lines,
                    // A new line starts on the first component, in packed RBC, platelets, fresh frozen plasma order,
                    // that no other line holds.
                    Actions::make([
                        Action::make('addComponent')
                            ->label('Add another component')
                            ->color('gray')
                            ->actionJs("const lines = \$get('lines'); if (lines < {$last}) { const taken = [1, 2, 3].filter((i) => i <= lines).map((i) => \$get('component_' + i)); const usual = {$usual}; const ranges = {$ranges}; const next = {$order}.find((value) => ! taken.includes(value)); \$set('component_' + (lines + 1), next); \$set('volume_' + (lines + 1), usual[next]); \$set('min_temp_c_' + (lines + 1), ranges[next][0]); \$set('max_temp_c_' + (lines + 1), ranges[next][1]); \$set('additive_solution_' + (lines + 1), 'NONE'); \$set('lines', lines + 1) }"),
                    ])->visibleJs("\$get('lines') < {$last}"),
                    ...BloodUnitWhenFields::make($this->getRecord()),
                    ...$this->notesSchema(),
                ]),
                ConfirmStep::make(
                    fn (Get $get): array => $this->processingFacts($get),
                ),
            ])
            ->modifyWizardUsing(ConfirmStep::withoutHeader())
            ->modalSubmitActionLabel('Record processing')
            ->authorize('processComponents')
            ->visible(fn (): bool => $this->canRecord(BloodUnitAction::ProcessedToComponent))
            ->action(function (array $data, Action $action) use ($last): void {
                $components = [];

                // Only the lines the browser showed; the rest still hold whatever was left in them.
                foreach (range(1, min((int) ($data['lines'] ?? 0), $last)) as $line) {
                    $component = $data['component_'.$line] ?? null;
                    $components[] = [
                        'component' => $component,
                        'volume_ml' => $data['volume_'.$line] ?? null,
                        'min_temp_c' => $data['min_temp_c_'.$line] ?? null,
                        'max_temp_c' => $data['max_temp_c_'.$line] ?? null,
                        'additive_solution' => $component === BloodComponent::PackedRbc->value ? ($data['additive_solution_'.$line] ?? null) : null,
                    ];
                }

                try {
                    $children = app(ProcessComponentAction::class)->handle(
                        $this->getRecord(),
                        ['components' => (int) ($data['lines'] ?? 0) > 0 ? $components : [], 'notes' => $data['notes'] ?? null, 'occurred_at' => BloodUnitWhenFields::stated($data)],
                        self::actor(),
                        baseVersion: (int) $this->getRecord()->version,
                    );
                } catch (ValidationException $exception) {
                    $this->refuse($action, $exception, 'The processing was not recorded.');
                }

                Notification::make()
                    ->success()
                    ->title($children->isEmpty()
                        ? 'Processing recorded — no components yielded'
                        : sprintf('Processing recorded — %d component(s) produced', $children->count()))
                    ->send();

                $this->refreshUnit();
            });
    }

    private function buildAliquotAction(): Action
    {
        return Action::make('aliquot')
            ->label('Split into aliquots')
            ->icon('heroicon-o-scissors')
            ->color('gray')
            ->modalHeading('Split this unit')
            ->modalDescription(fn (): string => 'A closed-system split into a smaller unit, drawn off this one. The new unit keeps this unit\'s expiration, type, component, additive solution and storage temperatures; only its volume differs.')
            ->steps([
                Step::make('Volume')->schema([
                    // One volume: the aliquot is filled to what it was split to. Checked in the browser as the box is
                    // left (it must be less than what this unit holds now), and again by the action.
                    // The label carries the limit: what the unit holds now is the most it can be split from.
                    TextInput::make('volume_ml')
                        ->label(fn (): string => 'Aliquot volume (mL) — less than the '.$this->getRecord()->current_approx_volume_ml.' mL this unit holds')
                        ->numeric()
                        ->integer()
                        ->required()
                        // Starts on half of what the unit holds now, rounded down; a unit of 1 mL cannot be split, so it starts empty.
                        ->default(fn (): ?int => intdiv($this->getRecord()->current_approx_volume_ml, 2) ?: null)
                        ->extraInputAttributes(fn (): array => [
                            'data-vital' => '1',
                            'data-vital-integer' => '1',
                            'data-vital-min' => '1',
                            'data-vital-max' => (string) max(0, $this->getRecord()->current_approx_volume_ml - 1),
                            'data-vital-message' => 'The aliquot must be a whole number of mL, less than the '.$this->getRecord()->current_approx_volume_ml.' mL this unit holds.',
                        ]),
                    ...BloodUnitWhenFields::make($this->getRecord()),
                    ...$this->notesSchema(),
                ]),
                ConfirmStep::make(
                    fn (Get $get): array => $this->aliquotFacts($get),
                ),
            ])
            ->modifyWizardUsing(ConfirmStep::withoutHeader())
            ->modalSubmitActionLabel('Split unit')
            ->authorize('aliquot')
            // R4.2.3: a reserved unit is cleared or released first: shown, but disabled, with the reason on hover.
            ->disabled(fn (): bool => $this->getRecord()->reservationBlockReason('splitting') !== null)
            ->tooltip(fn (): ?string => $this->getRecord()->reservationBlockReason('splitting'))
            // R4.2.3: legal from STORED only, and never on an aliquot - the domain refuses both, so the
            // button is simply absent rather than present and failing.
            ->visible(function (): bool {
                $unit = $this->getRecord();

                return $this->canRecord(BloodUnitAction::Aliquoted)
                    && $unit->derivation_type !== DerivationType::Aliquot;
            })
            ->action(function (array $data, Action $action): void {
                try {
                    app(AliquotUnitAction::class)->handle(
                        $this->getRecord(),
                        [...$data, 'occurred_at' => BloodUnitWhenFields::stated($data)],
                        self::actor(),
                        baseVersion: (int) $this->getRecord()->version,
                    );
                } catch (ValidationException $exception) {
                    $this->refuse($action, $exception, 'The aliquot was not recorded.');
                }

                Notification::make()->success()->title('Aliquot created')->send();

                $this->refreshUnit();
            });
    }

    private function buildRecordScreeningAction(): Action
    {
        return Action::make('recordScreening')
            ->label('Record screening result')
            ->icon('heroicon-o-beaker')
            ->color('gray')
            ->modalHeading('Record the donation screening result')
            ->modalDescription(fn (): string => $this->screeningWaitingUnits()
                ? 'One pilot-tube test covers every unit from the same donation. A pass moves the units into storage; a fail holds them for discard and asks for the donor deferral now, in the same step.'
                : 'No unit of this donation is waiting for it any more, so nothing is stored or moved: the result is recorded on the donation. A reactive test still defers the donor permanently.')
            ->steps([
                Step::make('Result')->schema([
                    // Which tests reacted. None ticked means every test was non-reactive: the donation passed.
                    CheckboxList::make('reactive')
                        ->label('Tests that were reactive')
                        ->helperText('Tick each test that reacted. If none did, leave them all unticked: the donation passed.')
                        ->options(ScreeningMarker::options())
                        ->columns(['default' => 1, 'sm' => 2]),
                    // B167: the screening confirms the blood type, starting on the one the donation's units carry. A different
                    // type replaces it on every unit of the donation and on the donor's record.
                    Select::make('blood_group')
                        ->label('Blood type')
                        ->options(fn (): array => $this->screeningWaitingUnits()
                            ? DonationStageForms::BLOOD_GROUPS
                            : ['NONE' => 'Result not reached', ...DonationStageForms::BLOOD_GROUPS])
                        ->native(false)
                        ->selectablePlaceholder(false)
                        ->default(fn (): string => $this->screeningWaitingUnits() ? $this->unitBloodGroup() : 'NONE')
                        ->helperText(fn (): string => $this->bloodGroupNote())
                        ->required(),
                    // R4.2.4: a reactive test always defers the donor permanently, so there is nothing to choose;
                    // the line is shown in the browser, with no request, once a test is ticked.
                    Text::make('The donor will be deferred permanently.')
                        ->color('gray')
                        ->visibleJs("(\$get('reactive') ?? []).length > 0"),
                    ...BloodUnitWhenFields::make($this->getRecord()),
                    Textarea::make('notes')
                        ->label('Notes')
                        ->rows(2)
                        ->maxLength(2000),
                ]),
                ConfirmStep::make(
                    fn (Get $get): array => $this->screeningFacts($get),
                ),
            ])
            ->modifyWizardUsing(ConfirmStep::withoutHeader())
            ->modalSubmitActionLabel('Record result')
            ->authorize('recordScreening')
            ->visible(fn (): bool => $this->screeningRecordable())
            ->action(function (array $data, Action $action): void {
                try {
                    app(RecordScreeningResultAction::class)->handle(
                        $this->getRecord(),
                        $this->screeningData($data),
                        self::actor(),
                        baseVersion: (int) $this->getRecord()->version,
                    );
                } catch (ValidationException $exception) {
                    $this->refuse($action, $exception, 'The screening result was not recorded.');
                }

                Notification::make()->success()->title('Screening result recorded')->send();
                $this->refreshUnit();
            });
    }

    /**
     * R4.2.5: recording a crossmatch carries on in the Record crossmatch wizard, with this unit already chosen:
     * the patient it is tested with, then the result.
     */
    private function buildRecordCrossmatchAction(): Action
    {
        return Action::make('recordCrossmatch')
            ->label('Record crossmatch result')
            ->icon(Heroicon::OutlinedBeaker)
            ->color('gray')
            ->authorize('recordCrossmatch')
            ->visible(fn (): bool => $this->canRecord(BloodUnitAction::PassedCrossmatching))
            ->url(fn (): string => RecordCrossmatch::getUrl(['unit' => $this->getRecord()->getKey()]));
    }

    /**
     * R4.2.6 (B165): the request this unit is linked to opens from here, since issuing and returning are the request's. Hidden when the
     * unit has no request, or one this facility may not read (a published network request opens; any other does not, R7.4).
     */
    private function buildGoToRequestAction(): Action
    {
        return Action::make('goToRequest')
            ->label('Go to request')
            ->icon(Heroicon::OutlinedClipboardDocumentList)
            ->color('gray')
            ->visible(fn (): bool => $this->readableRequest($this->getRecord()) !== null)
            ->url(fn (): ?string => ($request = $this->readableRequest($this->getRecord())) === null ? null : BloodRequestResource::getUrl('view', ['record' => $request]));
    }

    /** R4.2.10 (B165): the batch this unit is in opens from here, when this facility sends it. Hidden otherwise. */
    private function buildGoToBatchAction(): Action
    {
        return Action::make('goToBatch')
            ->label('Go to batch')
            ->icon(Heroicon::OutlinedTruck)
            ->color('gray')
            ->visible(fn (): bool => $this->outboundBatch($this->getRecord()) !== null)
            ->url(fn (): ?string => ($batch = $this->outboundBatch($this->getRecord())) === null ? null : OutboundBatchResource::getUrl('view', ['record' => $batch]));
    }

    /** The request the unit's slot belongs to, when this facility may read it (its own, or a published network one). */
    private function readableRequest(BloodUnit $unit): ?BloodRequest
    {
        $requestId = $unit->requestUnit?->blood_request_id;

        return $requestId === null ? null : BloodRequestResource::getEloquentQuery()->find($requestId);
    }

    /**
     * R8.2: opens the browser's print dialog on the label. The full label is gated on the unit's screening and
     * status, shown but disabled with the reason on hover; the minimal label (QR code and serial number) has no gate.
     * Printing records nothing.
     */
    private function buildPrintLabelAction(bool $full): Action
    {
        $labels = app(UnitLabel::class);

        return Action::make($full ? 'printFullLabel' : 'printMinimalLabel')
            ->label($full ? 'Print full label' : 'Print serial only')
            ->icon(Heroicon::OutlinedPrinter)
            ->color('gray')
            ->authorize('printLabel')
            ->disabled(fn (): bool => $full && $labels->fullLabelBlocker($this->getRecord()) !== null)
            ->tooltip(fn (): ?string => $full ? $labels->fullLabelBlocker($this->getRecord()) : null)
            ->action(function () use ($full, $labels): void {
                $unit = $this->getRecord();

                // The button is already disabled; a crafted call is turned away here.
                if ($full && ($reason = $labels->fullLabelBlocker($unit)) !== null) {
                    Notification::make()->danger()->title('The full label was not printed')->body($reason)->send();

                    return;
                }

                $label = view('filament.facility.unit-label', [
                    'full' => $full,
                    'fields' => $labels->fields($unit),
                    'qr' => $labels->qrCode($unit),
                ])->render();

                $this->js('window.printUnitLabel('.Js::from($label).')');
            });
    }

    /**
     * R4.2.8: the physical disposal. For a unit already awaiting discard it confirms the bag was destroyed;
     * for a unit being processed, quarantined or stored it records that staff discarded it, and asks for
     * the reason; a stored unit reserved for a transfer is cleared first. There is no role gate (R4.2.8), only custody.
     */
    private function buildConfirmDiscardAction(): Action
    {
        $awaiting = fn (): bool => $this->getRecord()->status === BloodUnitStatus::ToDiscard;

        return Action::make('confirmDiscard')
            ->label(fn (): string => $awaiting() ? 'Confirm physical disposal' : 'Discard unit')
            ->icon('heroicon-o-trash')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading(fn (): string => $awaiting() ? 'Confirm this unit was physically destroyed?' : 'Discard this unit?')
            ->modalDescription(fn (): string => ($awaiting()
                ? 'This is the terminal record for the unit, and it permanently closes its history: R4.2.8 refuses any backdated correction once a disposal is on file. Only confirm the bag has actually been destroyed.'
                : 'Use this for a unit that is being thrown out before it expired or failed screening. It is the terminal record for the unit and permanently closes its history, and a request slot it was linked to is released. Only record it once the bag has actually been destroyed.'))
            ->schema([
                ...BloodUnitWhenFields::make($this->getRecord()),
                // The reason is required unless the unit is already awaiting discard: nothing else says why it goes.
                Textarea::make('notes')
                    ->label($awaiting() ? 'Notes' : 'Reason')
                    ->rows(2)
                    ->maxLength(2000)
                    ->required(! $awaiting()),
            ])
            ->authorize('discard')
            ->visible(fn (): bool => in_array($this->getRecord()->status, BloodUnitLifecycleService::discardable(), true))
            // R4.2.8: a unit set aside for a facility has its reservation cleared first (a unit linked to a request can
            // be discarded, which releases the slot): shown, but disabled, with the reason on hover.
            ->disabled(fn (): bool => ! $awaiting() && $this->getRecord()->reservationBlockReason('discarding', linkedBlocks: false) !== null)
            ->tooltip(fn (): ?string => $awaiting() ? null : $this->getRecord()->reservationBlockReason('discarding', linkedBlocks: false))
            ->action(function (array $data, Action $action): void {
                try {
                    app(DiscardBloodUnitAction::class)->handle(
                        $this->getRecord(),
                        self::actor(),
                        notes: $data['notes'] ?? null,
                        baseVersion: (int) $this->getRecord()->version,
                        occurredAt: BloodUnitWhenFields::stated($data),
                    );
                } catch (ValidationException $exception) {
                    $this->refuse($action, $exception, 'The disposal was not recorded.');
                }

                Notification::make()->success()->title('Disposal recorded')->send();
                $this->refreshUnit();
            });
    }

    /** Linked to one of this facility's own requests and not yet crossmatched with that request's patient. */
    private function needsCrossmatch(): bool
    {
        $unit = $this->getRecord();
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        return $staff !== null
            && $unit->request_unit_id !== null
            && $unit->request_id !== null
            && app(CrossmatchPatientFinder::class)->reservedFor($staff, $unit) !== null;
    }

    /**
     * B58: what the Check step of Record screening result lists: the result, the tests ticked, the deferral (always
     * permanent for a reactive test) and the time, as entered.
     *
     * @return array<string, string>
     */
    private function screeningFacts(Get $get): array
    {
        $reactive = array_values((array) ($get('reactive') ?? []));
        $facts = ['Result' => $reactive === [] ? '**Passed**' : '**Failed**'];

        // B167: said plainly when the type confirmed is not the one the units carry.
        $group = (string) ($get('blood_group') ?? ($this->screeningWaitingUnits() ? $this->unitBloodGroup() : 'NONE'));
        $facts['Blood type'] = match (true) {
            $group === 'NONE' => '**Result not reached**',
            ! $this->screeningWaitingUnits() => '**'.$group.'** (the donor\'s record follows; the units are not changed)',
            $group === $this->unitBloodGroup() => '**'.$group.'**',
            default => '**'.$group.'** (changed from '.$this->unitBloodGroup().': every unit of the donation takes it, and the donor\'s record follows)',
        };

        if ($reactive !== []) {
            $facts['Reactive tests'] = collect($reactive)->map(fn (string $test): string => ScreeningMarker::tryFrom($test)?->getLabel() ?? $test)->implode(', ');
            $facts['Deferral'] = '**Permanent**';
        }

        return $this->withWhenAndNotes($facts, $get);
    }

    /**
     * B58: what the Check step of Record processing lists: each component with its volume, temperatures and additive.
     *
     * @return array<string, string>
     */
    private function processingFacts(Get $get): array
    {
        $lines = (int) ($get('lines') ?? 0);
        $facts = [];

        if ($lines < 1) {
            $facts['Components'] = '**None**';
        }

        foreach (range(1, max($lines, 0)) as $line) {
            if ($line < 1) {
                continue;
            }

            $component = BloodComponent::tryFrom((string) $get('component_'.$line));
            $additive = $component === BloodComponent::PackedRbc ? AdditiveSolution::tryFrom((string) $get('additive_solution_'.$line)) : null;

            $facts['Component '.$line] = '**'.($component?->getLabel() ?? 'Component').'**, '.(int) $get('volume_'.$line).' mL, '
                .(int) $get('min_temp_c_'.$line).' to '.(int) $get('max_temp_c_'.$line).' °C'
                .($additive === null ? '' : ', additive '.$additive->getLabel());
        }

        return $this->withWhenAndNotes($facts, $get);
    }

    /**
     * B58: what the Check step of Split lists: the volume entered and the time.
     *
     * @return array<string, string>
     */
    private function aliquotFacts(Get $get): array
    {
        return $this->withWhenAndNotes(['Aliquot volume' => '**'.(int) ($get('volume_ml') ?? 0).' mL**'], $get);
    }

    /**
     * The time and the notes every unit action asks, after its own lines; the notes only when written.
     *
     * @param  array<string, string>  $facts
     * @return array<string, string>
     */
    private function withWhenAndNotes(array $facts, Get $get): array
    {
        $facts['When'] = ConfirmStep::when($get);

        return filled($get('notes')) ? $facts + ['Notes' => (string) $get('notes')] : $facts;
    }

    /**
     * R4.2's consolidated table decides whether an event is legal from the unit's
     * current status - the same mapping the recording action enforces. Read from
     * here rather than restated, so a button can never appear for an action the
     * domain will refuse.
     */
    /**
     * What the screening form sends on: the result follows the ticked tests (none ticked is a pass).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function screeningData(array $data): array
    {
        $reactive = array_values($data['reactive'] ?? []);

        return [
            'result' => $reactive !== [] ? 'FAILED' : 'PASSED',
            'reactive' => $reactive,
            'blood_group' => $data['blood_group'] ?? null,
            'notes' => $data['notes'] ?? null,
            'occurred_at' => BloodUnitWhenFields::stated($data),
        ];
    }

    /**
     * A refused step: the domain's own message, so staff see which rule refused it. The window stays
     * open so the time or the field can be put right. (The error is keyed by field name, which the
     * modal's own fields would not show.)
     */
    private function refuse(Action $action, ValidationException $exception, string $fallback): void
    {
        Notification::make()
            ->danger()
            ->title('Not recorded')
            ->body((string) (collect($exception->errors())->flatten()->first() ?? $fallback))
            ->send();

        $action->halt();
    }

    /**
     * After an action: reload the unit and build the header actions again, so the main button, the menus and the
     * sections all follow its new state at once. The header actions were built before the action ran, and which one
     * is the main button is decided when they are built. The history below is its own component and is not redrawn
     * with the page, so it is told to read again.
     */
    private function refreshUnit(): void
    {
        $this->getRecord()->refresh();
        $this->attempts = [];
        $this->cachedHeaderActions = [];
        $this->cacheInteractsWithHeaderActions();
        $this->fillForm();
        $this->dispatch('timeline-changed');
    }

    private function canRecord(BloodUnitAction $action): bool
    {
        return app(BloodUnitLifecycleService::class)
            ->nextStatus($action, $this->getRecord()->status) !== null;
    }

    /** B167: the blood type ("O+") this unit, and so its donation, carries now. */
    private function unitBloodGroup(): string
    {
        $unit = $this->getRecord();

        return $unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-');
    }

    /**
     * B167: what the blood type box says under it: what the initial screening found and what the donor's record held before, so
     * a type typed wrongly there is not carried on by clicking through; and what a different type does.
     */
    private function bloodGroupNote(): string
    {
        $attempt = $this->donationAttempt($this->getRecord());
        $screened = $attempt?->blood_type === null ? null : $attempt->blood_type.($attempt->rh_factor === 'POSITIVE' ? '+' : '-');
        $donor = $attempt?->donor;
        $recorded = $donor?->blood_type === null ? null : $donor->blood_type.($donor->rh_factor === 'POSITIVE' ? '+' : '-');

        $lines = array_filter([
            $screened === null ? null : 'The initial screening found '.$screened.'.',
            $recorded === null ? null : 'The donor\'s record now says '.$recorded.'.',
            $this->screeningWaitingUnits()
                ? 'A different type is the one the donation is stored as: every unit of it takes the new type, the donor\'s record follows, and a unit linked to a request of another type is unlinked.'
                : 'The units are gone, so they are not changed. The donor\'s record follows this result unless a more recent one is on record.',
        ]);

        return implode(' ', $lines);
    }

    /** R4.2.4: a unit of the donation is still waiting for its screening result, so the result moves units (the normal case). */
    private function screeningWaitingUnits(): bool
    {
        return BloodUnit::query()
            ->where('root_id', $this->getRecord()->root_id)
            ->where('status', BloodUnitStatus::Quarantined->value)
            ->exists();
    }

    /**
     * R4.2.4, B167: the screening result is recorded on the whole-blood unit, the one a donation starts from, while the donation
     * has none: for units still waiting, or, once they are gone (expired, discarded, or never made), on the donation alone. A
     * component does not take it. A donation made here is needed for the second case, since the deferral belongs to its attempt.
     */
    private function screeningRecordable(): bool
    {
        $unit = $this->getRecord();

        if ($unit->parent_id !== null || $unit->derivation_type !== null || $unit->root_id !== $unit->serial_number || $unit->final_screened_at !== null) {
            return false;
        }

        if ($this->screeningWaitingUnits()) {
            return true;
        }

        return in_array($unit->status, [BloodUnitStatus::ProcessedToComponent, BloodUnitStatus::ToDiscard, BloodUnitStatus::Discarded], true)
            && DonationAttempt::query()->where('collected_blood_id', $unit->serial_number)->exists();
    }

    /**
     * @return array<Components>
     */
    private function notesSchema(): array
    {
        return [
            Textarea::make('notes')
                ->label('Notes')
                ->rows(2)
                ->maxLength(2000),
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

    /**
     * @return array<class-string>
     */
    public function getRelationManagers(): array
    {
        return [
            TimelineRelationManager::class,
        ];
    }
}
