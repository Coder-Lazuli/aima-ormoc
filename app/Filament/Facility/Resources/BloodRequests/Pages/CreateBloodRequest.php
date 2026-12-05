<?php

namespace App\Filament\Facility\Resources\BloodRequests\Pages;

use App\Actions\CreateBloodRequestAction;
use App\Actions\LinkUnitsToRequestAction;
use App\Actions\PublishBloodRequestAction;
use App\Enums\BloodComponent;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\KeepsFormDraft;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Forms\BloodRequestFields;
use App\Filament\Forms\ConfirmStep;
use App\Filament\Forms\PatientSelect;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\Patient;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodRequests\RequestShape;
use App\Services\BloodUnits\BatchRequestRules;
use App\Services\BloodUnits\BatchUnitRules;
use App\Services\BloodUnits\RequestStock;
use App\Services\BloodUnits\ReservableUnitFinder;
use App\Services\BloodUnits\UnitCard;
use App\Services\FacilityPersonnelDirectory;
use App\Services\PatientBloodType;
use App\Support\BloodTypeOptions;
use App\Support\ShortCode;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;

/**
 * R5.1: record a physician's request for a patient.
 *
 * A Page rather than a CreateRecord because the request is not a plain model
 * insert: CreateBloodRequestAction owns the whole transaction, including
 * deriving from_verified_bsf_id from the actor so the denormalized copy can
 * never be set independently of who is really filing it, and creating one
 * blood_request_units row per unit asked for with its own REQUEST_MADE entry.
 *
 * A wizard (B186): the request (who, which patient, the blood, what is needed), the units from this facility's own stock that
 * will fill its slots (skippable), and a review with Create and, where it applies, Create & publish. The request is created
 * private; publishing is one-way and is offered only while a slot is still open and the facility holds no matching unit it
 * could link (RequestStock). Each Next keeps the entry as a draft (R8.4).
 *
 * @property-read Schema $form
 */
class CreateBloodRequest extends Page
{
    use HasGroupedBreadcrumbs;
    use KeepsFormDraft;

    protected static string $resource = BloodRequestResource::class;

    protected string $view = 'filament.donations.record';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Record a blood request';

    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    public function mount(): void
    {
        abort_unless(BloodRequestResource::canCreate(), 403);

        $this->restoreDraft([]);
    }

    protected function draftForm(): string
    {
        return 'create-blood-request';
    }

    /**
     * The request's own choices and the units chosen; never what the last step offers, which is the person's to decide each time.
     *
     * @return list<string>
     */
    protected function draftFields(): array
    {
        return [
            'is_emergency', 'physician', 'patient', 'blood_type', 'lines', 'units',
            ...collect(self::lineNumbers())->flatMap(fn (int $line): array => ['component_'.$line, 'quantity_'.$line])->all(),
        ];
    }

    /** The units that cannot be chosen now (each is checked as a scan is, against what the draft asks for) are left out. */
    protected function cleanDraft(): ?string
    {
        $units = $this->chosenUnits();
        $kept = [];

        foreach ($units as $serial) {
            if (($this->checkScan('serial', $serial, null, null, $kept)['ok'] ?? false) === true) {
                $kept[] = $serial;
            }
        }

        $this->data['units'] = $kept;

        if (count($kept) === count($units)) {
            return null;
        }

        $left = count($units) - count($kept);

        return sprintf('%d %s can no longer be chosen and %s left out.', $left, $left === 1 ? 'unit' : 'units', $left === 1 ? 'was' : 'were');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Wizard::make([$this->requestStep(), $this->unitsStep(), $this->reviewStep()])
                        // Enter inside a field must not submit the whole form: it adds the scanned unit.
                        ->extraAlpineAttributes([
                            'x-on:keydown.enter' => 'if ($event.target.matches(\'input:not([type=checkbox]):not([type=radio])\')) { $event.preventDefault() }',
                        ])
                        ->nextAction(fn (Action $action): Action => $action->extraAttributes(['class' => 'wizard-next']))
                        // The review step ends on Create and Create & publish, where Next is on the other steps, with Back on the left.
                        ->submitAction($this->reviewButtons()),
                ])
                    ->livewireSubmitHandler('submit'),
            ])
            ->statePath('data');
    }

    /**
     * Who ordered it, for whom, what blood and how much of it. Passing it checks the patient's blood type against their open
     * requests, which the submit checks again (R5.6).
     */
    private function requestStep(): Step
    {
        return Step::make('Request')
            ->description('The physician, the patient and the blood')
            ->afterValidation(function (): void {
                $this->assertPatientTypeFree();
                $this->dropUnitsWhenNoneFit();
                $this->saveDraft();
            })
            ->schema([
                // The one fact the toggle's helper text does not already carry is when publication happens, so it moves up into the
                // section description rather than sitting below the control as a second grey sentence saying the same thing.
                Section::make('Priority')
                    ->description('The request starts private to your facility. You can publish it on the last step, if units are still needed.')
                    ->schema([
                        BloodRequestFields::emergency(),
                    ]),

                // R5.1: who ordered it. Chosen from the facility's physicians, or added there (R3.8), and it starts empty:
                // the person recording the request is seldom the physician.
                Section::make('Physician')
                    ->description('The physician who ordered this request.')
                    ->schema([
                        BloodRequestFields::physician((int) Filament::getTenant()?->getKey()),
                    ]),

                Section::make('Patient')
                    ->description('Every request in this system is for a specific patient. If the need is general inventory rather than one person, that is not a request here.')
                    ->schema([
                        // R5.6: chosen from the facility's patients, or added there; it starts empty.
                        // R5.6: a patient has one blood type, so choosing one fills in the type of their latest request. The patients
                        // found by a search arrive with their types (rememberPatientBloodTypes), and the browser sets the field from them,
                        // so it fills the moment the patient is chosen; the type stays editable, and the server refuses another type while
                        // one of the patient's requests is open. A new patient or type starts the units again: the units fit the patient.
                        PatientSelect::make('patient', (int) Filament::getTenant()?->getKey(), remembersBloodTypes: true)
                            ->label('Patient')
                            ->afterStateUpdatedJs("const type = \$wire.patientBloodTypes?.['p' + \$state]; if (type) { \$set('blood_type', type) } \$set('units', [])")
                            ->required(),
                    ]),

                Section::make('Blood')
                    ->description('A slot matches on type, Rh factor, and component exactly. A donor is only ever matched into a slot asking for precisely what they donated, so this needs to be right.')
                    ->schema([
                        BloodRequestFields::bloodType()->afterStateUpdatedJs("\$set('units', [])"),
                    ]),

                Section::make('Units needed')
                    ->description('Each unit asked for becomes its own tracked slot, so a request for three whole-blood units and two packed red cells carries five slots, each linked, crossmatched, and issued on its own.')
                    ->schema([
                        Text::make('One line per component, at most one of each.')->color('gray'),
                        Hidden::make('lines')->default(1),
                        ...$this->componentLines(),
                        // A new line starts on the first component that no other line holds.
                        Actions::make([
                            Action::make('addComponent')
                                ->label('Add another component')
                                ->color('gray')
                                ->actionJs("const lines = \$get('lines'); const taken = ".Js::from(self::lineNumbers()).".filter((i) => i <= lines).map((i) => \$get('component_' + i)); const next = ".Js::from(array_keys(BloodComponent::options())).".find((value) => ! taken.includes(value)); \$set('component_' + (lines + 1), next); \$set('quantity_' + (lines + 1), 1); \$set('lines', lines + 1); \$set('units', [])"),
                        ])->visibleJs("\$get('lines') < ".count(BloodComponent::options())),
                    ]),
            ]);
    }

    /**
     * The units of this facility's own stock that will fill the slots, chosen from the list or scanned: optional, since a facility
     * may have none of the blood. Each is checked as it is chosen with the rules the link uses (BatchRequestRules), against what
     * the first step asked for: exactly its blood type and Rh, a component with a slot still open, and no failed crossmatch with
     * the patient.
     */
    private function unitsStep(): Step
    {
        return Step::make('Units')
            ->description('Fill slots from your own stock, or skip')
            ->visible(fn (): bool => $this->anyUnitFits())
            ->afterValidation(fn () => $this->saveDraft())
            ->schema([
                $this->heading('Units', 'Choose units from your own stock for the slots, or go on with none: the slots stay open'),

                ViewField::make('units')
                    ->hiddenLabel()
                    ->view('filament.forms.unit-scanner')
                    ->viewData(fn (): array => [
                        'note' => 'Only stored units of exactly the request\'s blood type and Rh, for a component it asked for. A unit that failed crossmatching with the patient is listed, blocked.',
                        'initial' => $this->cards($this->chosenUnits()),
                        'emptyText' => 'No unit chosen: the slots stay open.',
                        ...$this->unitPickerData(),
                    ])
                    ->default([]),
            ]);
    }

    /** The buttons the last step ends on: Create always, Create & publish only where it applies. */
    private function reviewButtons(): HtmlString
    {
        return new HtmlString(Blade::render(<<<'BLADE'
            <div class="flex flex-wrap items-center justify-end gap-3">
                <x-filament::button type="button" wire:click="submit(false)" wire:loading.attr="disabled" wire:target="submit">Create</x-filament::button>
                @if ($publish)
                    <x-filament::button type="button" wire:click="mountAction('createAndPublish')">Create &amp; publish</x-filament::button>
                @endif
            </div>
            BLADE, ['publish' => $this->canPublish()]));
    }

    /** Create & publish asks first: it tells donors and the network, and cannot be undone. */
    public function createAndPublishAction(): Action
    {
        return Action::make('createAndPublish')
            ->label('Create & publish')
            ->visible(fn (): bool => $this->canPublish())
            ->requiresConfirmation()
            ->modalHeading('Create and publish this request?')
            ->modalDescription('Publishing makes the request visible to every verified blood service facility and to donors, and tells the eligible donors of a matching blood type. It cannot be undone.')
            ->modalSubmitActionLabel('Create & publish')
            ->action(fn () => $this->submit(true));
    }

    /** What will be made; the buttons are the form's own (reviewButtons). */
    private function reviewStep(): Step
    {
        return Step::make('Review')
            ->description('Check before the request is made')
            ->schema([
                $this->heading('Review', 'Check before the request is made'),

                Html::make(fn (): HtmlString => ConfirmStep::lines($this->reviewFacts())),
            ]);
    }

    /** @return list<int> */
    private static function lineNumbers(): array
    {
        return range(1, count(BloodComponent::options()));
    }

    /**
     * The component lines: one per component at most, shown and hidden in the browser by `lines`, so adding
     * and removing a line never leaves the page; only Next and the submit go to the server. A line's choices leave
     * out the components the other showing lines already hold. A change of a line starts the units again.
     *
     * @return list<Section>
     */
    private function componentLines(): array
    {
        $values = array_keys(BloodComponent::options());
        $all = Js::from(self::lineNumbers());
        $lines = [];

        foreach (self::lineNumbers() as $line) {
            $lines[] = Section::make()
                ->columns(2)
                ->visibleJs("\$get('lines') >= {$line}")
                ->schema([
                    Select::make('component_'.$line)
                        ->label('Component')
                        ->options(BloodComponent::options())
                        ->default($values[$line - 1])
                        ->selectablePlaceholder(false)
                        ->native()
                        ->afterStateUpdatedJs("\$set('units', [])")
                        ->extraInputAttributes([
                            // Kept in step by the browser alone: re-applied when a line changes or goes, and
                            // again if a re-render puts a hidden option back.
                            'x-init' => "\$el.applyTaken = () => { const taken = {$all}.filter((i) => i !== {$line} && i <= \$get('lines')).map((i) => \$get('component_' + i)); [...\$el.options].forEach((option) => { const off = taken.includes(option.value); if (option.hidden !== off) option.hidden = off; if (option.disabled !== off) option.disabled = off }) }; \$el.applyTaken(); new MutationObserver(() => \$el.applyTaken()).observe(\$el, { childList: true, subtree: true, attributes: true, attributeFilter: ['hidden', 'disabled'] })",
                            'x-effect' => '$el.applyTaken?.()',
                        ]),
                    // Checked by the browser when the form is submitted, and only while the line is showing.
                    TextInput::make('quantity_'.$line)
                        ->label('How many')
                        ->default(1)
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(99)
                        ->afterStateUpdatedJs("\$set('units', [])")
                        ->extraInputAttributes(['x-bind:required' => "\$get('lines') >= {$line}"]),
                    // The lines after this one move up into its place; the last line stays.
                    Actions::make([
                        Action::make('removeComponent'.$line)
                            ->label('Remove')
                            ->icon('heroicon-o-trash')
                            ->color('danger')
                            ->link()
                            ->actionJs("const lines = \$get('lines'); for (let i = {$line}; i < lines; i++) { \$set('component_' + i, \$get('component_' + (i + 1))); \$set('quantity_' + i, \$get('quantity_' + (i + 1))) } \$set('lines', lines - 1); \$set('units', [])"),
                    ])->columnSpanFull()->visibleJs("\$get('lines') > 1"),
                ]);
        }

        return $lines;
    }

    /**
     * The blood types of the patients a search just found, by patient (`p` and the id), as the form's own choice (`A|POSITIVE`); a patient
     * with none yet is left out. Read by the patient field's script, which fills the blood type from it.
     *
     * @var array<string, string>
     */
    public array $patientBloodTypes = [];

    /** @param  list<int|string>  $ids */
    public function rememberPatientBloodTypes(array $ids): void
    {
        $this->patientBloodTypes = Patient::query()
            ->forFacility((int) Filament::getTenant()?->getKey())
            ->whereIn('id', $ids)
            ->whereNotNull('blood_type')
            ->get()
            ->mapWithKeys(fn (Patient $patient): array => ['p'.$patient->getKey() => $patient->blood_type.'|'.$patient->rh_factor])
            ->all();
    }

    /**
     * R5.6: a patient with an open request of another blood type is told when the first step is passed, not only at the end. The
     * submit asks again, holding the patient.
     *
     * @throws ValidationException
     */
    private function assertPatientTypeFree(): void
    {
        $patient = $this->chosenPatient();
        $shape = $this->shape();

        if ($patient === null || $shape === null) {
            return;
        }

        $message = app(PatientBloodType::class)->refusal($patient, $shape->type, $shape->rhFactor);

        if ($message !== null) {
            throw ValidationException::withMessages(['data.blood_type' => $message]);
        }
    }

    /** The patient chosen on the first step, when it is one of this facility's (a patient added in place is on the list already). */
    private function chosenPatient(): ?Patient
    {
        $choice = (string) ($this->data['patient'] ?? '');

        return ctype_digit($choice) ? Patient::query()->forFacility((int) Filament::getTenant()?->getKey())->find((int) $choice) : null;
    }

    /**
     * What the first step asked for, as the units are looked for by; null while the blood type is not chosen. A request that is not
     * made yet has no slots, so they are counted from the lines the browser showed.
     */
    private function shape(): ?RequestShape
    {
        $group = explode('|', (string) ($this->data['blood_type'] ?? ''));

        if (count($group) !== 2) {
            return null;
        }

        return new RequestShape(
            (int) $this->staff()->bsf_verified_id,
            $group[0],
            $group[1],
            $this->chosenPatient()?->getKey(),
            null,
            $this->slotCounts(),
        );
    }

    /**
     * How many units of each component the lines ask for, a component on two lines counted together.
     *
     * @return array<string, int>
     */
    private function slotCounts(): array
    {
        $counts = [];

        for ($line = 1; $line <= min((int) ($this->data['lines'] ?? 0), count(BloodComponent::options())); $line++) {
            $component = $this->data['component_'.$line] ?? null;
            $quantity = (int) ($this->data['quantity_'.$line] ?? 0);

            if (is_string($component) && array_key_exists($component, BloodComponent::options()) && $quantity > 0) {
                $counts[$component] = ($counts[$component] ?? 0) + min($quantity, 99);
            }
        }

        return $counts;
    }

    /**
     * Whether the facility holds a unit that could fill a slot the first step asked for (RequestStock): the Units step is only there
     * then, since with none there is nothing to choose and Next goes on to the review.
     */
    private function anyUnitFits(): bool
    {
        $shape = $this->shape();

        return $shape === null || ($shape->components() !== [] && app(RequestStock::class)->matching($shape)->exists());
    }

    /** Units chosen for a first step that has since changed to one with nothing to choose are not kept. */
    private function dropUnitsWhenNoneFit(): void
    {
        if (! $this->anyUnitFits()) {
            $this->data['units'] = [];
        }
    }

    /** @return list<string> the serial numbers of the units chosen */
    private function chosenUnits(): array
    {
        return array_values(array_map('strval', (array) ($this->data['units'] ?? [])));
    }

    /**
     * Whether the review offers Create & publish: a slot is still open once the chosen units fill theirs, and the facility holds no
     * matching unit it could link instead (RequestStock). Where it does not apply the button is not there; the request's page shows
     * Publish disabled, with the reason.
     */
    private function canPublish(): bool
    {
        $shape = $this->shape();

        if ($shape === null || ! app(BloodRequestVisibility::class)->actsOnRequests($this->staff())) {
            return false;
        }

        $taken = $this->unitsOf($this->chosenUnits())->countBy(fn (BloodUnit $unit): string => (string) $unit->component)->all();

        return $shape->without($taken)->components() !== []
            && app(RequestStock::class)->publishRefusalFor($shape, $this->chosenUnits()) === null;
    }

    /**
     * The review's lines, as entered.
     *
     * @return array<string, string>
     */
    private function reviewFacts(): array
    {
        $shape = $this->shape();
        $facility = (int) $this->staff()->bsf_verified_id;
        $units = $this->unitsOf($this->chosenUnits());
        $slots = collect($this->slotCounts())->map(fn (int $count, string $component): string => $count.' × '.(BloodComponent::tryFrom($component)?->getLabel() ?? $component))->implode(', ');

        return array_filter([
            'Emergency' => ($this->data['is_emergency'] ?? false) ? '**Yes**' : 'No',
            'Physician' => filled($this->data['physician'] ?? null) ? app(FacilityPersonnelDirectory::class)->labelOf($facility, $this->data['physician']) : null,
            'Patient' => $this->chosenPatient()?->name,
            'Blood type' => $shape === null ? null : '**'.(BloodTypeOptions::combined()[$shape->type.'|'.$shape->rhFactor] ?? $shape->type.'|'.$shape->rhFactor).'**',
            'Units needed' => $slots,
            'From your stock' => $units->isEmpty() ? 'None: the slots stay open' : $units->map(fn (BloodUnit $unit): string => ShortCode::of((string) $unit->getKey()))->implode(', '),
        ], fn (?string $value): bool => $value !== null && $value !== '');
    }

    /** @return array<string, mixed> */
    private function unitPickerData(): array
    {
        $shape = $this->shape();
        $page = $this->openUnits(0, '', $this->chosenUnits());

        return [
            'compatible' => $page['cards'],
            'total' => $page['total'],
            'label' => 'Compatible',
            'slots' => collect($shape?->open ?? [])->mapWithKeys(fn (int $count, string $component): array => [BloodComponent::tryFrom($component)?->getLabel() ?? $component => $count])->all(),
            // What the first step asked for: a different one starts the step again.
            'signature' => 'new-request|'.$shape?->type.$shape?->rhFactor.'|'.$shape?->patientId.'|'.collect($shape?->open ?? [])->map(fn (int $count, string $component): string => $component.$count)->implode(','),
        ];
    }

    /**
     * One page of the units that fit, for the browser's "View more" and search, leaving out the ones it has added. It only reads,
     * and only this facility's own units.
     *
     * @param  list<string>  $added  serial numbers already added
     * @return array{cards: list<array<string, mixed>>, total: int}
     */
    public function openUnits(int $offset = 0, string $search = '', array $added = []): array
    {
        $shape = $this->shape();

        if ($shape === null) {
            return ['cards' => [], 'total' => 0];
        }

        $finder = app(ReservableUnitFinder::class);
        $page = $finder->page($finder->forRequest($shape->facilityId, $shape->type, $shape->rhFactor, $shape->components()), $search, $offset, $added, null, $shape->patientId);

        // Each unit's serial number opens the unit's page (in a new tab, from the card).
        $page['cards'] = array_map(fn (array $card): array => [...$card, 'url' => BloodUnitResource::getUrl('view', ['record' => $card['serial']])], $page['cards']);

        return $page;
    }

    /** The one scan's answer, for the box: whether the unit may fill a slot, and what to show of it. */
    public function checkScan(string $mode, ?string $serial, ?string $din, ?string $product, array $scanned = []): array
    {
        $staff = $this->staff();
        $shape = $this->shape();
        $rules = app(BatchUnitRules::class);
        $unit = $rules->find((int) $staff->bsf_verified_id, $mode === 'serial' ? $serial : null, $mode === 'label' ? $din : null, $mode === 'label' ? $product : null);

        // A number that is a DIN names several units until its product code is given: the box asks for it (R8.1).
        if ($unit === null && $mode === 'serial' && $rules->dinKnown((int) $staff->bsf_verified_id, (string) $serial)) {
            return ['ok' => false, 'needsProduct' => true, 'reason' => ''];
        }

        if ($shape === null || $unit === null || ! $rules->mayActOn($unit, $staff)) {
            return ['ok' => false, 'reason' => 'No unit with that number is held by this facility.'];
        }

        if (in_array((string) $unit->getKey(), array_map('strval', $scanned), true)) {
            return ['ok' => false, 'reason' => 'Already scanned.'];
        }

        // The slots count the units the scans before it have taken.
        $taken = $this->unitsOf(array_map('strval', $scanned))->countBy(fn (BloodUnit $other): string => (string) $other->component)->all();
        $reason = app(BatchRequestRules::class)->unitRefusalFor($unit, $shape, $taken);

        return $reason !== null ? ['ok' => false, 'reason' => $reason] : ['ok' => true, 'unit' => $this->card($unit)];
    }

    /**
     * This facility's units with these serial numbers, in the order given.
     *
     * @param  array<int, mixed>  $serials
     * @return Collection<int, BloodUnit>
     */
    private function unitsOf(array $serials): Collection
    {
        $serials = array_values(array_map('strval', $serials));

        return BloodUnit::query()
            ->where('kept_by_verified_bsf', (int) $this->staff()->bsf_verified_id)
            ->whereIn('serial_number', $serials)
            ->get()
            ->sortBy(fn (BloodUnit $unit): int => (int) array_search((string) $unit->getKey(), $serials, true))
            ->values();
    }

    /**
     * What the box shows of the units already chosen.
     *
     * @param  list<string>  $serials
     * @return list<array<string, mixed>>
     */
    private function cards(array $serials): array
    {
        return $this->unitsOf($serials)->map(fn (BloodUnit $unit): array => $this->card($unit))->all();
    }

    /** @return array<string, mixed> */
    private function card(BloodUnit $unit): array
    {
        return [...UnitCard::of($unit), 'url' => BloodUnitResource::getUrl('view', ['record' => $unit])];
    }

    private function heading(string $title, string $description): Html
    {
        return Html::make(new HtmlString(
            '<div><h2 style="font-size: 1rem; font-weight: 600; line-height: 1.5rem;">'.e($title).'</h2>'
                .'<p style="font-size: 0.875rem; opacity: 0.7;">'.e($description).'</p></div>',
        ));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->discardDraftAction(),
            Action::make('back')
                ->label('Back to blood requests')
                ->link()
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(BloodRequestResource::getUrl('index')),
        ];
    }

    /**
     * Makes the request, links the chosen units to its slots, and publishes it when asked. The request stands once it is made: a
     * unit that cannot be linked any more is named, and a publish that is refused (stock appeared, a slot was filled) says why.
     */
    public function submit(bool $publish = false): void
    {
        $data = $this->form->getState();

        // Type and Rh are chosen together; the action takes them apart.
        [$data['blood_type'], $data['rh_factor']] = explode('|', (string) $data['blood_type']);

        // Only the lines the browser showed; the rest still hold whatever was left in them.
        $data['slots'] = collect(range(1, min((int) ($data['lines'] ?? 0), count(BloodComponent::options()))))
            ->map(fn (int $line): array => ['component' => $data['component_'.$line] ?? null, 'quantity' => $data['quantity_'.$line] ?? null])
            ->all();

        $serials = array_values(array_map('strval', (array) ($data['units'] ?? [])));
        $actor = self::actor();

        // The action names a field by its own name; the form's fields are under `data`, where Filament highlights the field in place.
        try {
            $request = app(CreateBloodRequestAction::class)->handle($data, $actor);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => [str_starts_with($field, 'data.') ? $field : 'data.'.$field => $messages])
                ->all());
        }

        Notification::make()->success()->title('Blood request recorded')->send();

        if ($serials !== []) {
            $this->linkUnits($request, $serials, $actor);
        }

        if (! ($publish && $this->publish($request, $actor))) {
            Notification::make()->success()->title('The request is private to your facility')->body('You can publish it from its page, once no matching unit of yours is left to link.')->send();
        }

        $this->forgetDraft();

        $this->redirect(BloodRequestResource::getUrl('view', ['record' => $request->getKey()]));
    }

    /** @param  list<string>  $serials */
    private function linkUnits(BloodRequest $request, array $serials, BsfStaffAccount $actor): void
    {
        try {
            $result = app(LinkUnitsToRequestAction::class)->handle($actor, $request, $serials);
        } catch (ValidationException|AuthorizationException $exception) {
            Notification::make()->warning()
                ->title('No unit was linked')
                ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->implode("\n") : $exception->getMessage())
                ->persistent()
                ->send();

            return;
        }

        $count = $result['linked']->count();

        if ($count > 0) {
            Notification::make()->success()->title(sprintf('%d %s linked to the request', $count, $count === 1 ? 'unit' : 'units'))->send();
        }

        if ($result['refused'] !== []) {
            Notification::make()->warning()
                ->title('Some units were not linked')
                ->body(collect($result['refused'])->map(fn (string $reason, string $serial): string => ShortCode::of($serial).': '.$reason)->implode("\n"))
                ->persistent()
                ->send();
        }
    }

    private function publish(BloodRequest $request, BsfStaffAccount $actor): bool
    {
        try {
            app(PublishBloodRequestAction::class)->handle($request->refresh(), $actor);
        } catch (ValidationException|AuthorizationException $exception) {
            Notification::make()->warning()
                ->title('The request was made but not published')
                ->body($exception instanceof ValidationException ? (string) collect($exception->errors())->flatten()->first() : $exception->getMessage())
                ->persistent()
                ->send();

            return false;
        }

        Notification::make()->success()->title('Request published')->body('Compatible donors are being notified, and the request is now visible across the network.')->send();

        return true;
    }

    private function staff(): BsfStaffAccount
    {
        return self::actor();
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
