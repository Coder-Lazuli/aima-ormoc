<?php

namespace App\Filament\Facility\Resources\DonationAttempts\Pages;

use App\Actions\CorrectDonationStageAction;
use App\Actions\LiftDeferralAction;
use App\Actions\RecordDonationStageAction;
use App\Actions\RecordLateScreeningResultAction;
use App\Actions\RevealScreeningResultAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\ProfileBlockStatus;
use App\Enums\ScreeningMarker;
use App\Enums\ScreeningResult;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\KeepsActionDraft;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptExitActions;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationStageForms;
use App\Filament\Facility\Resources\DonationAttempts\RelationManagers\TimelineRelationManager;
use App\Filament\Forms\ConfirmStep;
use App\Filament\Forms\DateTimeFields;
use App\Filament\Infolist\Components\DonationStageProgressEntry;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\Profile;
use App\Models\ScreeningReveal;
use App\Services\Donations\DonationTargetService;
use App\Services\FacilityPersonnelDirectory;
use App\Support\BloodDropIcon;
use App\Support\DonationStageRules;
use App\Support\ShortCode;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * R4.1 — the one page a staff member works a donation attempt from.
 *
 * Where the attempt stands, what happened and when, who the donor is and whether they may
 * give, where the unit is going. Beside it, the one thing to do next: "Record <stage>" opens a
 * slide-over with who did it, whether it passed or failed (a failure is the deferral), that
 * result's own fields and when it happened; cancel and change target sit with it. There is no wizard: a stage already recorded is shown, read-only, in
 * the results, and corrections are not offered here.
 *
 * No domain rules live here. Every write goes through `RecordDonationStageAction` (or the
 * target and deferral actions beside it) with the version this page holds.
 */
class ViewDonationAttempt extends ViewRecord
{
    use HasGroupedBreadcrumbs;
    use KeepsActionDraft;

    protected static string $resource = DonationAttemptResource::class;

    /**
     * The attempt's version as this page last showed it. Livewire reloads the attempt on every
     * request, so what staff were looking at has to be remembered here to tell that someone
     * else has moved it since. Locked: it is the page's own bookkeeping, not an input.
     */
    #[Locked]
    public ?int $seenVersion = null;

    /** Why the page just refreshed itself, shown at the top until the next write. */
    #[Locked]
    public ?string $changedNotice = null;

    public function getHeading(): string
    {
        return $this->getRecord()->donor?->profile?->full_name ?? 'Donation attempt';
    }

    public function getSubheading(): Htmlable
    {
        return new HtmlString(Blade::render(
            '<x-donation-attempt-subheading :attempt="$attempt" />',
            ['attempt' => $this->getRecord()],
        ));
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->seenVersion = (int) $this->getRecord()->version;
    }

    /**
     * Whether the attempt moved since this page showed it. If it did, the page reloads what is
     * now true and says so, generically ("check the updated data"), naming who made the latest
     * entry; the caller stops, so nothing is written against a picture that is out of date.
     *
     * Asked when an action is opened (the click is already a request) and again when it is
     * submitted, since a slide-over can stay open while the donor is in the chair.
     */
    private function changedSinceSeen(): bool
    {
        $current = DonationAttempt::query()->whereKey($this->getRecord()->getKey())->first();

        if ($current === null || (int) $current->version === (int) $this->seenVersion) {
            return false;
        }

        $latest = $current->timeline()->with('recordedBy.user')->orderByDesc('id')->first();
        $name = $latest?->recordedBy?->user?->name;

        $this->changedNotice = 'This attempt was updated'.(filled($name) ? ' by '.$name : '').' while you were working. Check the updated data.';
        $this->record = $current;
        $this->seenVersion = (int) $current->version;
        $this->fillForm();
        $this->refreshInfolist();
        $this->dispatch('timeline-changed');

        return true;
    }

    /** After this page's own write: what it shows is current, so there is nothing to warn of. */
    private function afterOwnWrite(): void
    {
        $this->seenVersion = (int) $this->getRecord()->version;
        $this->changedNotice = null;
        $this->fillForm();
        $this->refreshInfolist();
        $this->dispatch('timeline-changed');
    }

    /**
     * Build the page's contents again from the record it now holds. The infolist is built once
     * per request and keeps the record it was built with, so without this a step recorded from
     * this page would leave the old values showing until the next request.
     */
    private function refreshInfolist(): void
    {
        $this->cacheSchema('infolist');
    }

    public function infolist(Schema $schema): Schema
    {
        // Read when the schema is built, and the schema is built again after a write
        // (refreshInfolist()): the page's record is replaced then, and what is shown must follow.
        $relations = [
            'donor.profile',
            'request',
            'walkinIntendedBsf',
            'collectedBlood.requestUnit',
            // R4.1: the collected unit names its own destination facility, so
            // the root block states it directly instead of relying solely on
            // the derived-unit list. A belongsTo, so one query at most.
            'collectedBlood.destinationBsf',
            'collectedBlood.timeline.recordedBy.user',
            'bloodDrive',
            'timeline',
            'producedUnits.requestUnit',
            'producedUnits.destinationBsf',
        ];

        return $schema
            ->record(fn (): DonationAttempt => $this->getRecord()->loadMissing($relations))
            ->columns(1)
            ->components([
                // Generic on purpose: what changed is on the page, and who made the latest entry
                // is named. Shown after the page refreshed itself because the attempt moved.
                Callout::make('Check the updated data')
                    ->description(fn (): ?string => $this->changedNotice)
                    ->warning()
                    ->visible(fn (): bool => filled($this->changedNotice)),

                // B93: from the first stage, so staff change the target before the two stages that depend on it.
                Callout::make('This donation cannot go on toward its request')
                    ->description(fn (DonationAttempt $record): ?string => ($reason = app(DonationTargetService::class)->blockedReason($record)) === null
                        ? null
                        : $reason.' Initial screening and collection cannot be passed until the target is changed. A failed result, changing the target and cancelling are still possible.')
                    ->danger()
                    ->visible(fn (DonationAttempt $record): bool => app(DonationTargetService::class)->blockedReason($record) !== null),

                Tabs::make('Donation details')
                    ->key('donation-details')
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Overview')
                            ->schema([
                                // Where the attempt stands. Filament 5.8
                                // ships no native read-only steps infolist entry and its schema
                                // Wizard is a form component needing a statePath, so this is a
                                // small presentational Entry driven by `status` alone.
                                Section::make('Progression')
                                    ->description('Follow the donor through each donation stage.')
                                    ->columns(2)
                                    ->hiddenLabel()
                                    ->schema([
                                        DonationStageProgressEntry::make('stage_progress')
                                            ->hiddenLabel()
                                            ->columnSpanFull(),
                                    ]),
                                Section::make('Attempt')
                                    ->id('attempt-details')
                                    ->description('Review visit details, the intended destination and the outcome.')
                                    ->schema([
                                        TextEntry::make('attempt_source')
                                            ->label('Came from')
                                            ->state(fn (DonationAttempt $record): string => $record->bloodDrive !== null
                                                ? 'Blood drive: '.$record->bloodDrive->venue_name
                                                : 'This blood bank'),
                                        TextEntry::make('started_at')->label('Began')->moment(),
                                        TextEntry::make('status')->label('Status')->badge(),
                                        TextEntry::make('ended_at')->label('Ended')->moment()->placeholder('Still open'),
                                        TextEntry::make('compatibility')
                                            ->label('Target compatibility')
                                            ->state(fn (DonationAttempt $record): string => app(DonationTargetService::class)->compatibilityLabel($record))
                                            ->badge()
                                            ->size(TextSize::Large)
                                            ->color(fn (string $state): string => match ($state) {
                                                'Compatible' => 'success',
                                                'Incompatible' => 'danger',
                                                default => 'gray',
                                            }),
                                        // The request's reference is this entry's entire value. It is shown short, with the
                                        // whole reference on hover and when copied, and it opens the request.
                                        TextEntry::make('request_id')
                                            ->label('Requested donation')
                                            ->formatStateUsing(fn (string $state): string => ShortCode::of($state))
                                            ->tooltip(fn (DonationAttempt $record): ?string => $record->request_id)
                                            ->url(fn (DonationAttempt $record): ?string => $record->request_id === null
                                                ? null
                                                : BloodRequestResource::getUrl('view', ['record' => $record->request_id]))
                                            ->color('primary')
                                            ->weight(FontWeight::SemiBold)
                                            ->copyable()
                                            ->copyableState(fn (DonationAttempt $record): ?string => $record->request_id)
                                            ->visible(fn (DonationAttempt $record): bool => $record->request_id !== null),
                                        TextEntry::make('walkin_target')
                                            ->label('Walk-in')
                                            ->state(fn (DonationAttempt $record): ?string => $record->walkin_intended_bsf_id !== null
                                                ? ($record->walkinIntendedBsf?->full_name ?? 'Another facility')
                                                : 'This facility')
                                            ->visible(fn (DonationAttempt $record): bool => $record->request_id === null),
                                        // R4.1: what another facility asked of the donation, when it did.
                                        TextEntry::make('walkin_collection_path')
                                            ->label('Collection')
                                            ->state(fn (DonationAttempt $record): string => $record->walkin_collection_path === BloodUnitStatus::Quarantined->value
                                                ? 'Kept as whole blood'
                                                : 'Processed to components')
                                            ->visible(fn (DonationAttempt $record): bool => $record->walkin_collection_path !== null),
                                        TextEntry::make('walkin_blood_group')
                                            ->label('Blood type wanted')
                                            ->state(fn (DonationAttempt $record): string => $record->walkin_blood_type === null
                                                ? 'Donor\'s blood type'
                                                : $record->walkin_blood_type.($record->walkin_rh_factor === 'POSITIVE' ? '+' : '-'))
                                            ->visible(fn (DonationAttempt $record): bool => $record->walkin_collection_path !== null),
                                        TextEntry::make('outcome_notes')
                                            ->label('Outcome notes')
                                            ->placeholder('No outcome recorded')
                                            ->columnSpanFull(),
                                    ])
                                    ->columns(2),
                                Section::make('Donor')
                                    ->id('donor-details')
                                    ->description('Check donor details, deferral status and previous donation.')
                                    ->schema([
                                        // The donor is this section's subject, so it leads and
                                        // spans the width instead of sitting in a column.
                                        TextEntry::make('donor.profile.full_name')
                                            ->label('Name')
                                            ->columnSpanFull(),
                                        TextEntry::make('donor_age')
                                            ->label('Age')
                                            ->state(fn (DonationAttempt $record): string => self::ageOf($record->donor?->profile))
                                            ->placeholder('—'),
                                        // R4.1: recorded when the attempt was made for a donor of 16 or 17; it is not edited, the attempt is cancelled instead.
                                        TextEntry::make('parental_consent')
                                            ->label('Parental consent')
                                            ->state('Given')
                                            ->visible(fn (DonationAttempt $record): bool => $record->parental_consent),
                                        TextEntry::make('donor.profile.sex')
                                            ->label('Sex')
                                            ->formatStateUsing(fn (mixed $state): ?string => filled($state) ? ucfirst(strtolower((string) $state)) : null)
                                            ->placeholder('—'),
                                        TextEntry::make('donor_blood_type')
                                            ->label('Blood type on record')
                                            ->state(fn (DonationAttempt $record): ?string => self::bloodTypeOf($record->donor))
                                            ->placeholder('Not recorded — typed at initial screening instead'),
                                        TextEntry::make('donor.deferral_status')
                                            ->label('Deferral')
                                            ->badge()
                                            ->color(fn (mixed $state): string => match ($state) {
                                                null => 'gray',
                                                DeferralSeverity::Temporary => 'warning',
                                                default => 'danger',
                                            })
                                            ->state(fn (DonationAttempt $record) => $record->donor?->deferral_status)
                                            ->placeholder('None'),
                                        TextEntry::make('donor.deferred_until')
                                            ->label('Deferral ends')
                                            ->day()
                                            // R4.2.4: only TEMPORARY carries an end date. An
                                            // indefinite or permanent deferral has none, and an
                                            // empty cell beside "Indefinite" is the honest
                                            // reading — not a missing value.
                                            ->visible(fn (DonationAttempt $record): bool => $record->donor?->deferral_status !== null)
                                            ->placeholder('No end date'),
                                        TextEntry::make('donor.profile.block_status')
                                            ->label('Profile')
                                            ->badge()
                                            ->color(fn (mixed $state): string => match ($state) {
                                                ProfileBlockStatus::Blocked => 'danger',
                                                default => 'gray',
                                            })
                                            ->state(fn (DonationAttempt $record) => $record->donor?->profile?->block_status)
                                            ->placeholder('Active'),
                                        TextEntry::make('last_donated')
                                            ->label('Last donated')
                                            ->state(fn (DonationAttempt $record): ?string => self::lastDonation($record->donor))
                                            ->placeholder('No previous donation on record'),
                                    ])
                                    ->columns(2),
                            ]),
                        Tab::make('Stage results')
                            ->schema([
                                Section::make('Stage results')
                                    ->description('Review the staff, measurements and times recorded at each stage.')
                                    ->columnSpanFull()
                                    ->schema([
                                        Fieldset::make('Interview')
                                            ->columnSpanFull()
                                            ->columns(2)
                                            ->id('stage-interview')
                                            ->schema([
                                                TextEntry::make('interviewed_by')->label('Interviewed by')->placeholder('—'),
                                                self::stageTime('interview_at', DonationAction::PassedInterview, 'interview'),
                                                $this->correctActions(DonationAction::PassedInterview),
                                            ]),
                                        Fieldset::make('Physical examination')
                                            ->columnSpanFull()
                                            ->id('stage-examination')
                                            // Values are shown as recorded. No units or clinical
                                            // interpretation are applied here, and a dash means
                                            // "not recorded", not "normal".
                                            ->schema([
                                                Text::make('Measurements are shown exactly as recorded; a dash means the value was not recorded.')
                                                    ->color('gray')
                                                    ->columnSpanFull(),
                                                TextEntry::make('examined_by')->label('Examined by')->placeholder('—'),
                                                TextEntry::make('blood_pressure_mmhg')->label('Blood pressure')->placeholder('—'),
                                                TextEntry::make('temperature_c')->label('Temperature')->placeholder('—'),
                                                TextEntry::make('pulse_rate_bpm')->label('Pulse')->placeholder('—'),
                                                TextEntry::make('weight_kg')->label('Weight')->placeholder('—'),
                                                self::stageTime('examination_at', DonationAction::PassedPhysicalExamination, 'examination'),
                                                $this->correctActions(DonationAction::PassedPhysicalExamination),
                                            ])
                                            ->columns(2),
                                        Fieldset::make('Checkup')
                                            ->columnSpanFull()
                                            ->columns(2)
                                            ->id('stage-checkup')
                                            ->schema([
                                                TextEntry::make('checked_up_by')->label('Checked up by')->placeholder('—'),
                                                self::stageTime('checkup_at', DonationAction::PassedCheckup, 'checkup'),
                                                $this->correctActions(DonationAction::PassedCheckup),
                                            ]),
                                        Fieldset::make('Initial screening')
                                            ->columnSpanFull()
                                            ->id('stage-screening')
                                            ->schema([
                                                TextEntry::make('screened_by')->label('Screened by')->placeholder('—'),
                                                TextEntry::make('screened_blood_type')
                                                    ->label('Blood type')
                                                    ->state(fn (DonationAttempt $record): ?string => $record->blood_type === null
                                                        ? null
                                                        : $record->blood_type.($record->rh_factor === 'POSITIVE' ? '+' : '-'))
                                                    ->placeholder('—'),
                                                TextEntry::make('hemoglobin')->label('Hemoglobin')
                                                    ->formatStateUsing(fn (mixed $state): ?string => is_numeric($state) ? $state.' g/dL' : $state)
                                                    ->placeholder('—'),
                                                self::stageTime('screening_at', DonationAction::PassedInitialScreening, 'screening'),
                                                $this->correctActions(DonationAction::PassedInitialScreening),
                                                $this->recordResultActions(),
                                            ])
                                            ->columns(2),
                                    ])
                                    ->columns(2),
                            ]),
                        Tab::make('Blood units')
                            ->schema([
                                Section::make('Blood units')
                                    ->description('Check the collected unit, screening result and units produced from it.')
                                    ->schema([
                                        Fieldset::make('Collected unit')
                                            ->columnSpanFull()
                                            ->id('stage-collection')
                                            ->schema([
                                                TextEntry::make('collected_blood_id')
                                                    ->label('Unit serial')
                                                    ->icon(Heroicon::OutlinedLink)
                                                    ->placeholder('Not collected')
                                                    // The unit's own page holds its whole history; this page is the visit.
                                                    ->url(fn (DonationAttempt $record): ?string => $record->collectedBlood !== null
                                                        ? ViewBloodUnit::getUrl(['record' => $record->collectedBlood])
                                                        : null)
                                                    ->weight(FontWeight::SemiBold),
                                                TextEntry::make('collected_by')->label('Collected by')->placeholder('—'),
                                                TextEntry::make('collectedBlood.status')->label('Unit status')->badge()->placeholder('—'),
                                                // B76: passed or failed, never the markers; an administrator of this bank reveals them.
                                                TextEntry::make('collected_screening')
                                                    ->label('Screening result')
                                                    ->badge()
                                                    ->state(fn (DonationAttempt $record): ?ScreeningResult => $record->collectedBlood?->screeningResult())
                                                    ->placeholder('Not screened'),
                                                // Standing is computed, never a stored status: a
                                                // unit is reserved iff request_unit_id or
                                                // destination_bsf_id is set, and is only called
                                                // "stored" once it has actually reached STORED.
                                                TextEntry::make('collected_standing')
                                                    ->label('Standing')
                                                    ->badge()
                                                    ->state(fn (DonationAttempt $record): ?string => $record->collectedBlood?->standingLabel())
                                                    ->placeholder('—'),
                                                TextEntry::make('collectedBlood.requestUnit.status')
                                                    ->label('Request unit status')
                                                    ->badge()
                                                    ->placeholder('—'),
                                                TextEntry::make('collectedBlood.destinationBsf.full_name')
                                                    ->label('Destination facility')
                                                    ->placeholder('—'),
                                            ])
                                            ->columns(2),

                                        // B76: the five markers, only while this administrator's reveal of them is running.
                                        Fieldset::make('Screening markers')
                                            ->columnSpanFull()
                                            ->columns(2)
                                            ->visible(fn (DonationAttempt $record): bool => $this->screeningRevealed($record))
                                            ->schema(collect(ScreeningMarker::cases())
                                                ->map(fn (ScreeningMarker $marker): TextEntry => TextEntry::make('marker_'.$marker->value)
                                                    ->label($marker->getLabel())
                                                    ->badge()
                                                    ->state(fn (DonationAttempt $record): string => match ($record->collectedBlood?->{$marker->value}) {
                                                        true => 'Reactive',
                                                        false => 'Non-reactive',
                                                        default => 'Not recorded',
                                                    })
                                                    ->color(fn (DonationAttempt $record): string => match ($record->collectedBlood?->{$marker->value}) {
                                                        true => 'danger',
                                                        false => 'success',
                                                        default => 'gray',
                                                    }))->all()),

                                        RepeatableEntry::make('producedUnits')
                                            ->columnSpanFull()
                                            ->label('Units produced')
                                            ->hiddenLabel()
                                            // producedUnits() resolves the whole family through
                                            // the root's write-once root_id, so a split at any
                                            // depth is surfaced. The collected unit is itself a
                                            // member of this set, but it is already shown above as the
                                            // Collected unit, so only what was derived from it is listed.
                                            ->state(fn (DonationAttempt $record) => $record->producedUnits
                                                ->reject(fn (BloodUnit $unit): bool => $unit->serial_number === $record->collected_blood_id)
                                                ->values())
                                            ->visible(fn (DonationAttempt $record): bool => $record->producedUnits
                                                ->contains(fn (BloodUnit $unit): bool => $unit->serial_number !== $record->collected_blood_id))
                                            ->schema([
                                                TextEntry::make('serial_number')
                                                    ->label('Unit serial')
                                                    ->icon(Heroicon::OutlinedLink)
                                                    ->url(fn (BloodUnit $record): string => ViewBloodUnit::getUrl(['record' => $record]))
                                                    ->weight(FontWeight::SemiBold),
                                                TextEntry::make('component'),
                                                // parent_id and derivation_type are columns on the
                                                // already-loaded rows, so naming the parent unit
                                                // costs no extra query.
                                                TextEntry::make('parent_id')
                                                    ->label('Derived from')
                                                    ->placeholder('—'),
                                                TextEntry::make('derivation_type')
                                                    ->label('Derivation type')
                                                    ->badge()
                                                    ->placeholder('—'),
                                                TextEntry::make('status')->badge(),
                                                TextEntry::make('standing')
                                                    ->label('Standing')
                                                    ->badge()
                                                    ->state(fn (BloodUnit $record): string => $record->standingLabel()),
                                                TextEntry::make('requestUnit.status')->label('Request unit status')->badge()->placeholder('—'),
                                                TextEntry::make('destinationBsf.full_name')->label('Intended facility')->placeholder('—'),
                                            ])
                                            ->columns(2),

                                    ])
                                    ->columns(2)
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('History')
                            ->schema([
                                $this->getRelationManagersContentComponent()->columnSpanFull(),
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

    /**
     * R4.1: the page a staff member works a donor from. One primary action records the stage
     * the donor is standing on (and only that one); the ways out of the pipeline sit beside it.
     * Change target stays outside the group on purpose: it is the one control that unblocks a
     * donor who cannot be collected toward what they were promised, and burying it a level
     * deep means staff stop at cancelling instead.
     *
     * @return array<Action | ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->guarded($this->buildRecordAction(), fn (DonationAttempt $record): array => [...$this->stageStart($record), ...$this->restoreActionDraft('recordNext', $this->stageStart($record))]),
            $this->guarded($this->buildChangeTargetAction()),
            // Once a unit exists, it has its own page; the visit only links to it.
            $this->guarded(Action::make('viewBloodUnit')
                ->label('View blood unit')
                ->icon(BloodDropIcon::outline())
                ->color('gray')
                ->visible(fn (DonationAttempt $record): bool => $record->collectedBlood !== null)
                ->url(fn (DonationAttempt $record): string => ViewBloodUnit::getUrl(['record' => $record->collectedBlood]))),
            ActionGroup::make([
                $this->guarded($this->buildCancelAction('cancelByDonor', 'Cancel (donor)', DonationAction::DonorCancelled, Heroicon::OutlinedUserMinus)),
                $this->guarded($this->buildCancelAction('cancelByBank', 'Cancel (blood bank)', DonationAction::BloodBankCancelled, Heroicon::OutlinedNoSymbol)),
            ])
                ->label('More')
                ->color('gray'),

            // R4.2.4: the lift lives here because the DEFERRED entry it has to void belongs to
            // this attempt's timeline. A lift is an administrative judgment made afterwards.
            $this->guarded(Action::make('liftDeferral')
                ->label('Lift deferral')
                ->icon('heroicon-o-arrow-path')
                ->color('primary')
                ->modalHeading('Lift this donor\'s deferral?')
                ->modalDescription('The original DEFERRED entry is kept and marked superseded rather than deleted, and a Deferral lifted entry is appended beside it. The donor becomes eligible to give again.')
                ->schema([
                    Textarea::make('reason')
                        ->label('Reason for lifting')
                        ->helperText('Recorded on the voided entry. A judgment that someone is now safe to give again is safety-relevant, so it cannot be left blank.')
                        ->rows(3)
                        ->maxLength(2000)
                        ->required(),
                ])
                ->authorize('liftDeferral')
                ->action(function (array $data, Action $action): void {
                    try {
                        app(LiftDeferralAction::class)->handle(
                            $this->getRecord()->donor,
                            $data,
                            self::actor(),
                        );
                    } catch (ValidationException $exception) {
                        // E.g. another administrator lifted it meanwhile: the domain's own message, not silence.
                        Notification::make()
                            ->danger()
                            ->title('Not recorded')
                            ->body((string) (collect($exception->errors())->flatten()->first() ?? 'The deferral was not lifted.'))
                            ->send();

                        $action->halt();

                        return;
                    }

                    Notification::make()->success()->title('Deferral lifted')->send();

                    $this->afterOwnWrite();
                })),

            // R4.2.4, B76: an administrator of this blood bank sees the donation's markers for 15 minutes, after a reason.
            $this->guarded(Action::make('revealScreening')
                ->label('Reveal screening result')
                ->icon(Heroicon::OutlinedEye)
                ->color('gray')
                ->modalHeading('Reveal the screening result?')
                ->modalDescription('The five markers are shown for '.ScreeningReveal::WINDOW_MINUTES.' minutes. Your reason is kept in this donation\'s log, which this blood bank\'s staff can read.')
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
                ->visible(fn (DonationAttempt $record): bool => $record->collectedBlood?->screeningResult() !== null
                    && ! $this->screeningRevealed($record))
                ->action(function (array $data, Action $action): void {
                    try {
                        app(RevealScreeningResultAction::class)->handle($this->getRecord(), $data, self::actor());
                    } catch (ValidationException $exception) {
                        Notification::make()
                            ->danger()
                            ->title('Not revealed')
                            ->body((string) (collect($exception->errors())->flatten()->first() ?? 'The screening result could not be revealed.'))
                            ->send();

                        $action->halt();

                        return;
                    } catch (AuthorizationException $exception) {
                        Notification::make()->danger()->title('Not allowed')->body($exception->getMessage())->send();
                        $action->halt();

                        return;
                    }

                    Notification::make()->success()->title('Screening result revealed')->body('Shown for '.ScreeningReveal::WINDOW_MINUTES.' minutes.')->send();

                    $this->afterOwnWrite();
                })),
        ];
    }

    /** B76: whether this administrator revealed the donation's markers within the last 15 minutes. */
    private function screeningRevealed(DonationAttempt $attempt): bool
    {
        return ScreeningReveal::isActiveFor($attempt, self::actor());
    }

    /**
     * The stage the attempt is waiting on, asked for in a slide-over with only its own fields
     * and when it happened. The write is `RecordDonationStageAction`, with the version the page
     * holds, so a page another user has moved on is refused rather than overwriting them.
     */
    private function buildRecordAction(): Action
    {
        return Action::make('recordNext')
            ->label(fn (DonationAttempt $record): string => DonationStageForms::label($record->status))
            ->icon(Heroicon::OutlinedPlusCircle)
            ->color('primary')
            ->slideOver()
            ->modalHeading(fn (DonationAttempt $record): string => DonationStageForms::label($record->status))
            ->modalSubmitActionLabel('Record')
            ->authorize('recordStage')
            // Only while the visit is running: deferred and ended attempts show no next stage.
            ->visible(fn (DonationAttempt $record): bool => $record->status->isOpen())
            ->steps(fn (DonationAttempt $record): array => [
                Step::make('Result')
                    // R8.4: what was entered is kept 24 hours, for this person, while the attempt waits on this stage; the link to
                    // throw it away shows only while there is one.
                    ->schema([
                        Hidden::make('draft_for'),
                        Actions::make([$this->discardActionDraftAction('recordNext', fn (): array => ['draft_for' => $this->getRecord()->status->value])])->key('stageDraftActions'),
                        ...DonationStageForms::form($record),
                    ])
                    ->afterValidation(fn () => $this->saveActionDraft('recordNext')),
                ConfirmStep::make(
                    fn (Get $get): array => $this->stageFacts($this->getRecord(), $get),
                ),
            ])
            ->modifyWizardUsing(ConfirmStep::withoutHeader())
            ->action(function (array $data, Action $action): void {

                $record = $this->getRecord();
                // A failure is the deferral; the form has left out the side that was not chosen.
                $failed = ($data['result'] ?? 'passed') === 'failed';
                $stage = $failed
                    ? DonationAction::Deferred
                    : DonationStageForms::actionFor($record->status);
                $at = self::statedTime($data);
                unset($data['occurred_at'], $data['when'], $data['result'], $data['draft_for']);

                // Both sides were on the form; only the chosen one is sent on.
                $deferral = ['severity', 'amount', 'unit', 'outcome_notes'];
                $data = $failed
                    ? array_intersect_key($data, array_flip([...$deferral, (string) $record->status->personColumn()]))
                    : array_diff_key($data, array_flip($deferral));

                try {
                    $this->record = app(RecordDonationStageAction::class)->handle(
                        attempt: $record,
                        action: $stage,
                        data: $data,
                        actor: self::actor(),
                        baseVersion: $record->version,
                        occurredAt: $at,
                    );
                } catch (ValidationException $exception) {
                    // The domain's own message, so staff see which rule refused it.
                    Notification::make()
                        ->danger()
                        ->title('Not recorded')
                        ->body((string) (collect($exception->errors())->flatten()->first() ?? 'The step was not recorded.'))
                        ->send();

                    $action->halt();

                    return;
                }

                Notification::make()->success()->title('Recorded')->send();

                $this->afterOwnWrite();
            });
    }

    /** R4.1: the button under a stage's result that corrects it, shown wherever the stage was passed and disabled, with the reason, once it cannot be. */
    private function correctActions(DonationAction $stage): Actions
    {
        return Actions::make([
            $this->guarded(
                $this->buildCorrectAction($stage),
                fn (DonationAttempt $record): array => DonationStageForms::correctionDefaults($record, $stage),
            ),
        ])
            ->key('correct'.Str::studly(DonationStageRules::stageKey($stage)).'Actions')
            ->columnSpanFull()
            ->alignEnd()
            ->visible(fn (): bool => CorrectDonationStageAction::hasResult($this->getRecord(), $stage));
    }

    /**
     * R4.1: a result recorded as passed, corrected while the attempt is open. The same form as the record form, for the
     * stage already passed: Passed replaces its values with others that pass (`CorrectDonationStageAction::handle`), Failed
     * is a deferral that names the stage (`defer`). The version the page holds goes with it, so a page another user has moved
     * on is refused rather than overwriting them.
     */
    private function buildCorrectAction(DonationAction $stage): Action
    {
        $key = DonationStageRules::stageKey($stage);

        return Action::make('correct'.Str::studly($key))
            ->label('Correct')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->size('sm')
            ->slideOver()
            ->modalHeading('Correct '.Str::lower(DonationStageRules::stageLabel($key)))
            ->modalDescription('Nothing recorded is erased. A correction is added to this attempt\'s history with what the values were, and choosing Failed defers the donor.')
            ->modalSubmitActionLabel('Save correction')
            ->authorize('recordStage')
            ->disabled(fn (): bool => CorrectDonationStageAction::blockedReason($this->getRecord(), $stage) !== null)
            ->tooltip(fn (): ?string => CorrectDonationStageAction::blockedReason($this->getRecord(), $stage))
            ->schema(fn (): array => DonationStageForms::correctionForm($this->getRecord(), $stage))
            ->action(function (array $data, Action $action) use ($stage): void {
                $record = $this->getRecord();
                $failed = ($data['result'] ?? 'passed') === 'failed';

                try {
                    // Both sides were on the form; only the chosen one is sent on.
                    $this->record = $failed
                        ? app(CorrectDonationStageAction::class)->defer(
                            $record,
                            $stage,
                            DeferralSeverity::from((string) ($data['severity'] ?? 'TEMPORARY')),
                            (string) ($data['outcome_notes'] ?? ''),
                            self::actor(),
                            $record->version,
                            $data['amount'] ?? null,
                            $data['unit'] ?? null,
                            self::statedTime($data),
                        )
                        : app(CorrectDonationStageAction::class)->handle(
                            $record,
                            $stage,
                            array_intersect_key($data, array_flip([
                                ...DonationStageRules::correctableFields($stage),
                                'blood_pressure_systolic',
                                'blood_pressure_diastolic',
                                'blood_group',
                                'reason',
                            ])),
                            self::actor(),
                            $record->version,
                        );
                } catch (ValidationException $exception) {
                    // The domain's own message, so staff see which rule refused it.
                    Notification::make()
                        ->danger()
                        ->title('Not corrected')
                        ->body((string) (collect($exception->errors())->flatten()->first() ?? 'The result was not corrected.'))
                        ->send();

                    $action->halt();

                    return;
                }

                Notification::make()->success()->title($failed ? 'Donor deferred' : 'Result corrected')->send();

                $this->afterOwnWrite();
            });
    }

    /**
     * B29: the button under the initial screening of an attempt that ended without a result. It is the pair of Correct (one
     * shows where the stage was passed, the other where it never was), so it is shown only where it can apply, and disabled
     * with the reason once a result has been recorded.
     */
    private function recordResultActions(): Actions
    {
        return Actions::make([
            $this->guarded(
                $this->buildRecordResultAction(),
                fn (DonationAttempt $record): array => [
                    'blood_group' => RecordLateScreeningResultAction::NONE,
                    // Most likely found while the donor was there, which is when the attempt ended.
                    'occurred_at' => ($record->ended_at ?? now())->format('Y-m-d H:i'),
                ],
            ),
        ])
            ->key('recordScreeningResultActions')
            ->columnSpanFull()
            ->alignEnd()
            ->visible(fn (): bool => RecordLateScreeningResultAction::isOffered($this->getRecord()));
    }

    /**
     * B29: the initial screening's result, recorded after the attempt ended without one. Nothing is passed or deferred and
     * the attempt's end stays as it was (`RecordLateScreeningResultAction`).
     */
    private function buildRecordResultAction(): Action
    {
        return Action::make('recordScreeningResult')
            ->label('Record result')
            ->icon(Heroicon::OutlinedBeaker)
            ->color('gray')
            ->size('sm')
            ->slideOver()
            ->modalHeading('Record initial screening result')
            ->modalDescription('For a donor whose attempt ended before the screening result was recorded. Nothing is passed or deferred, the attempt stays as it ended, and this is recorded once and cannot be edited.')
            ->modalSubmitActionLabel('Record result')
            ->authorize('recordStage')
            ->disabled(fn (): bool => RecordLateScreeningResultAction::blockedReason($this->getRecord()) !== null)
            ->tooltip(fn (): ?string => RecordLateScreeningResultAction::blockedReason($this->getRecord()))
            ->schema(fn (): array => [
                ...DonationStageForms::personFields($this->getRecord(), DonationAttemptStatus::WaitingInitialScreening),
                Select::make('blood_group')
                    ->label('Blood type')
                    ->options([RecordLateScreeningResultAction::NONE => 'Result not reached', ...DonationStageForms::BLOOD_GROUPS])
                    ->native(false)
                    ->selectablePlaceholder(false)
                    ->default(RecordLateScreeningResultAction::NONE)
                    ->helperText('The donor\'s recorded blood type follows this result unless a more recent one is on record.')
                    ->required(),
                TextInput::make('hemoglobin')
                    ->label('Hemoglobin')
                    ->numeric()
                    ->step(0.1)
                    ->suffix('g/dL')
                    ->helperText('As measured. Leave empty if it was not measured.'),
                DateTimeFields::make('occurred_at')
                    ->label('Found at')
                    ->earliest(fn (): ?Carbon => $this->getRecord()->started_at?->copy()->startOfMinute())
                    ->latestIsNow()
                    ->help('From while the attempt was open: never before it started or after it ended.')
                    ->required(),
            ])
            ->action(function (array $data, Action $action): void {
                $record = $this->getRecord();

                try {
                    $this->record = app(RecordLateScreeningResultAction::class)->handle($record, $data, self::actor(), $record->version);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Result not recorded')
                        ->body((string) (collect($exception->errors())->flatten()->first() ?? 'The result was not recorded.'))
                        ->send();

                    $action->halt();

                    return;
                }

                $donorRecord = $this->record->timeline()->where('action', DonationAction::ScreeningResultRecorded->value)->latest('id')->first()?->details['donor_record'] ?? null;

                Notification::make()->success()->title('Result recorded')->body($donorRecord)->send();

                $this->afterOwnWrite();
            });
    }

    private function buildCancelAction(string $name, string $label, DonationAction $action, Heroicon $icon): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color('danger')
            ->modalHeading($label)
            ->authorize('recordStage')
            // The kebab holds only cancelling, which an ended attempt no longer offers.
            ->visible(fn (DonationAttempt $record): bool => $record->status->isOpen())
            ->schema(fn (DonationAttempt $record): array => [
                ...DonationAttemptExitActions::cancelSchema(),
                ...DonationStageForms::whenFields($record),
            ])
            ->action(function (array $data) use ($action): void {

                $at = self::statedTime($data);
                unset($data['occurred_at'], $data['when']);

                try {
                    $this->record = DonationAttemptExitActions::commit($this->getRecord(), $action, $data, $at);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->danger()
                        ->title('Not recorded')
                        ->body((string) (collect($exception->errors())->flatten()->first() ?? 'The cancellation was not recorded.'))
                        ->send();

                    return;
                }

                $this->afterOwnWrite();
            });
    }

    /** R4.1: the change is its own wizard (ChangeDonationTarget), opened from here while the donation is in progress. */
    private function buildChangeTargetAction(): Action
    {
        return Action::make('changeTarget')
            ->label('Change target')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('gray')
            ->authorize('recordStage')
            // At any point of the donation, until it ends.
            ->visible(fn (DonationAttempt $record): bool => $record->status->isOpen())
            ->labeledFrom('sm')
            ->url(fn (DonationAttempt $record): string => ChangeDonationTarget::getUrl(['record' => $record]));
    }

    /**
     * The time staff stated, or null for now: only when "earlier" was chosen and a time given, so
     * a time left in the hidden field after choosing "now" is not used.
     *
     * @param  array<string, mixed>  $data
     */
    /** The boxes of the passed side, by the key the form holds them under: label, and what follows the value. */
    private const STAGE_VALUES = [
        'temperature_c' => ['Temperature', ' °C'],
        'pulse_rate_bpm' => ['Pulse rate', ' bpm'],
        'weight_kg' => ['Weight', ' kg'],
        'blood_group' => ['Blood type', ''],
        'hemoglobin' => ['Hemoglobin', ' g/dL'],
        'collection_path' => ['Collection path', ''],
        'anticoagulant' => ['Anticoagulant', ''],
        'volume_ml' => ['Volume', ' mL'],
    ];

    /** The measurements and the choices of a stage recording that a draft may keep; never the time, which starts on now. */
    private const STAGE_DRAFT_FIELDS = [
        'result', 'severity', 'amount', 'unit', 'outcome_notes',
        'blood_pressure_systolic', 'blood_pressure_diastolic', 'temperature_c', 'pulse_rate_bpm', 'weight_kg',
        'blood_group', 'hemoglobin',
        'collection_path', 'anticoagulant', 'volume_ml', 'min_temp_c', 'max_temp_c', 'collection_notes',
    ];

    /** What the stage slide-over starts with: its starting values, and the stage it was opened for (a draft belongs to that stage). */
    private function stageStart(DonationAttempt $record): array
    {
        return [...DonationStageForms::defaults($record), 'draft_for' => $record->status->value];
    }

    /** @return list<string> */
    protected function actionsKeepingDrafts(): array
    {
        return ['recordNext'];
    }

    /** A draft belongs to the attempt and the stage; null once the attempt stands on another stage or has ended. */
    protected function actionDraftKey(string $action, array $state): ?string
    {
        $record = $this->getRecord();
        $stage = (string) ($state['draft_for'] ?? '');

        if ($action !== 'recordNext' || $stage === '' || $record->status->value !== $stage) {
            return null;
        }

        // Somebody else may have moved the attempt on since this page was drawn.
        $standing = DonationAttempt::query()->whereKey($record->getKey())->where('status', $stage)->exists();

        return $standing ? 'record-stage:'.$record->getKey().':'.$stage : null;
    }

    /** @return list<string> */
    protected function actionDraftFields(string $action, array $state): array
    {
        $person = $this->getRecord()->status->personColumn();

        return [...self::STAGE_DRAFT_FIELDS, ...($person === null ? [] : [$person])];
    }

    protected function actionDraftDefaults(string $action, array $state): array
    {
        return DonationStageForms::defaults($this->getRecord());
    }

    /**
     * A person who cannot be chosen now is dropped, and so is a blood type or a collection path the target has since fixed or
     * that the stage does not take: the form's own value stands.
     */
    protected function cleanActionDraft(string $action, array $draft, array $state): array
    {
        $record = $this->getRecord();
        $person = $record->status->personColumn();

        if ($person !== null && isset($draft[$person]) && ! array_key_exists((string) $draft[$person], app(FacilityPersonnelDirectory::class)->options($record->blood_bank_id))) {
            unset($draft[$person]);
        }

        if ($record->status !== DonationAttemptStatus::WaitingInitialScreening || DonationStageForms::wantedBloodGroup($record) !== null) {
            unset($draft['blood_group']);
        }

        if (isset($draft['collection_path']) && (DonationStageForms::lockedCollectionPath($record) !== null || ! array_key_exists((string) $draft['collection_path'], DonationStageForms::collectionPathOptions($record)))) {
            unset($draft['collection_path']);
        }

        return $draft;
    }

    /** Who did the step, by the column that holds the name. */
    private const STAGE_PEOPLE = [
        'interviewed_by' => 'Interviewed by',
        'examined_by' => 'Examined by',
        'checked_up_by' => 'Checked up by',
        'screened_by' => 'Screened by',
        'collected_by' => 'Collected by',
    ];

    /**
     * B58: what the Check step of the stage slide-over lists: who did it, the result with its boxes (or the deferral
     * for a failure), and the time, as entered.
     *
     * @return array<string, string>
     */
    private function stageFacts(DonationAttempt $record, Get $get): array
    {
        $person = $record->status->personColumn();
        $facts = $person !== null && filled($get($person)) ? [self::STAGE_PEOPLE[$person] => app(FacilityPersonnelDirectory::class)->labelOf($record->blood_bank_id, $get($person))] : [];

        if (($get('result') ?? 'passed') === 'failed') {
            $facts['Result'] = '**Failed**';
            $facts['Deferral'] = match ($get('severity') ?? 'TEMPORARY') {
                'INDEFINITE' => '**Indefinite**',
                'PERMANENT' => '**Permanent**',
                default => 'Temporary, **'.(int) ($get('amount') ?? 0).' '.($get('unit') ?? 'months').'**',
            };

            if (filled($get('outcome_notes'))) {
                $facts['Notes'] = (string) $get('outcome_notes');
            }
        } else {
            $facts['Result'] = '**Passed**';

            if (filled($get('blood_pressure_systolic'))) {
                $facts['Blood pressure'] = $get('blood_pressure_systolic').'/'.$get('blood_pressure_diastolic').' mmHg';
            }

            foreach (self::STAGE_VALUES as $key => [$label, $unit]) {
                if (filled($get($key))) {
                    $facts[$label] = match ($key) {
                        'collection_path' => Str::headline((string) $get($key)),
                        'anticoagulant' => str_replace('_', '-', (string) $get($key)),
                        default => $get($key).$unit,
                    };
                }
            }

            if (filled($get('min_temp_c')) && filled($get('max_temp_c'))) {
                $facts['Storage'] = $get('min_temp_c').' to '.$get('max_temp_c').' °C';
            }

            if (filled($get('collection_notes'))) {
                $facts['Notes'] = (string) $get('collection_notes');
            }
        }

        $facts['When'] = ConfirmStep::when($get);

        return $facts;
    }

    private static function statedTime(array $data): ?Carbon
    {
        if (($data['when'] ?? null) === 'now' || blank($data['occurred_at'] ?? null)) {
            return null;
        }

        return Carbon::parse((string) $data['occurred_at']);
    }

    /**
     * The one place a header action is made safe against a page that went stale, so no action
     * has to remember to be: every action in `getHeaderActions()` passes through here.
     *
     * Opened, it refuses to open if the attempt moved since the page showed it; submitted, it
     * refuses to write for the same reason. `$fill` is what the action's form starts with.
     * The marker lets a test list any action that was added without it.
     *
     * @param  (\Closure(DonationAttempt): array<string, mixed>)|null  $fill
     */
    private function guarded(Action $action, ?\Closure $fill = null): Action
    {
        return $action
            ->extraAttributes(['data-stale-guard' => '1'], merge: true)
            ->mountUsing(function (?Schema $schema, Action $mounted) use ($fill): void {
                if ($this->changedSinceSeen()) {
                    $mounted->cancel();

                    return;
                }

                $schema?->fill($fill !== null ? $fill($this->getRecord()) : null);
            })
            ->before(function (Action $submitted): void {
                if ($this->changedSinceSeen()) {
                    $submitted->cancel();
                }
            });
    }

    /**
     * When a recorded stage happened, read from its timeline entry: the pass, or the deferral that
     * ended the attempt at this stage.
     */
    private static function stageTime(string $name, DonationAction $action, string $stage): TextEntry
    {
        return TextEntry::make($name)
            ->label('When')
            ->state(fn (DonationAttempt $record) => ($record->timeline->firstWhere('action', $action)
                ?? $record->timeline->first(fn ($entry): bool => $entry->action === DonationAction::Deferred
                    && ($entry->details['stage'] ?? null) === $stage)
                // B29: the initial screening's result recorded after the attempt ended.
                ?? ($stage === 'screening' ? $record->timeline->firstWhere('action', DonationAction::ScreeningResultRecorded) : null))?->occured_at)
            ->moment()
            ->placeholder('—');
    }

    /**
     * The donor's type in the notation on a bag label, with its sign (O+, AB-). Just the type
     * when only that is on record; nothing when neither is.
     */
    private static function bloodTypeOf(?Donor $donor): ?string
    {
        $type = $donor?->blood_type;

        if (blank($type)) {
            return null;
        }

        $rh = $donor->rh_factor instanceof \BackedEnum ? $donor->rh_factor->value : $donor->rh_factor;

        return match ($rh) {
            'POSITIVE' => $type.'+',
            'NEGATIVE' => $type.'-',
            default => (string) $type,
        };
    }

    /**
     * Age from the profile's birthdate. Null rather than a guess when there is
     * no birthdate: an eligibility-looking number invented from a missing
     * record is worse than an empty cell.
     */
    private static function ageOf(?Profile $profile): ?string
    {
        $birthdate = $profile?->birthdate;

        if ($birthdate === null) {
            return null;
        }

        return Carbon::parse($birthdate)->age.' years';
    }

    /**
     * The donor's previous completed donation, from their other attempts —
     * excluding this one, so an in-progress visit does not read as their last
     * donation. R4.4's interval is 90 days, which is stated so a staff member
     * can tell at a glance whether this donor is anywhere near it.
     */
    private static function lastDonation(?Donor $donor): ?string
    {
        $previous = $donor?->donationAttempts()
            ->where('status', DonationAttemptStatus::Donated->value)
            ->where('ended_at', '<', now())
            ->orderByDesc('ended_at')
            ->first();

        if ($previous === null) {
            return null;
        }

        $days = $previous->ended_at->diffInDays(now());

        return sprintf('%s — %d day%s ago', $previous->ended_at->format('M j, Y'), $days, $days === 1 ? '' : 's');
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
     * The attempt's timeline uses the plugin's table layout through a relation manager.
     *
     * @return array<class-string>
     */
    public function getRelationManagers(): array
    {
        return [
            TimelineRelationManager::class,
        ];
    }
}
