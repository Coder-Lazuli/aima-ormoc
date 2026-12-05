<?php

namespace App\Filament\Facility\Resources\BloodUnits\Pages;

use App\Actions\RecordCrossmatchResultAction;
use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitWhenFields;
use App\Filament\Facility\Resources\Patients\PatientResource;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\Patient;
use App\Services\BloodUnits\BatchUnitRules;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\CrossmatchPatientFinder;
use App\Support\ShortCode;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.5: record a crossmatch result, one step at a time, skipping the step whose answer the page was opened with.
 *
 * Opened from a unit's page (`?unit=`) the unit is known: the steps are the patient, then the result. The patient is one search field
 * over this facility's own patients, filled in when the unit is reserved for one of them, with no way to add a person (the request
 * that names a patient has already added them).
 *
 * Opened from a patient's page (`?patient=`) the patient is known: the steps are the unit, then the result. The unit is chosen as in
 * a batch, from a list or by scanning it, but only one can be chosen; the unit linked to a request of the patient starts chosen.
 *
 * Whatever cannot be chosen is shown with the reason (CrossmatchPatientFinder); a pair already crossmatched cannot be chosen again,
 * since a result cannot be taken back.
 *
 * @property-read Schema $form
 */
class RecordCrossmatch extends Page
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = BloodUnitResource::class;

    protected string $view = 'filament.donations.record';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Record crossmatch result';

    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    /** The unit the page was opened for (`?unit=`), or null when it is chosen in the first step. */
    public ?string $unitSerial = null;

    /** The patient the page was opened for (`?patient=`), or null when it is chosen in the first step; the staff return to their page. */
    public ?int $fromPatientId = null;

    public function mount(): void
    {
        abort_unless(BloodUnitResource::canViewAny(), 403);

        $wantsUnit = filled(request()->query('unit'));
        $unit = $wantsUnit ? $this->openedUnit() : null;
        $patient = filled(request()->query('patient')) ? $this->openedPatient() : null;

        if (($wantsUnit && $unit === null) || (! $wantsUnit && $patient === null)) {
            Notification::make()->warning()
                ->title('Crossmatch not started')
                ->body($wantsUnit
                    ? 'Only a stored unit that this facility holds, and that has not expired, can be crossmatched.'
                    : (filled(request()->query('patient'))
                        ? 'Only one of this facility\'s patients who is not blocked and has an open blood request can be crossmatched.'
                        : 'Open it from a unit\'s or a patient\'s page.'))
                ->send();

            $this->redirect(filled(request()->query('patient')) && ! $wantsUnit && ctype_digit((string) request()->query('patient'))
                ? PatientResource::getUrl('view', ['record' => (int) request()->query('patient')])
                : BloodUnitResource::getUrl());

            return;
        }

        $this->unitSerial = $unit?->getKey();
        $this->fromPatientId = $patient?->getKey();

        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $linked = $unit === null && $patient !== null && $staff !== null ? app(CrossmatchPatientFinder::class)->linkedUnit($staff, $patient) : null;

        // A fill leaves the fields' own defaults out, so the ones that start chosen are stated here: the patient the page was opened for,
        // else the patient of the request the unit is reserved for; and the unit of the patient's request, when there is one.
        $this->form->fill([
            'units' => $linked === null ? [] : [(string) $linked->getKey()],
            'patient_id' => $this->fromPatientId !== null ? (string) $this->fromPatientId : $this->reservedPatientId(),
            'result' => 'PASSED',
            'when' => 'now',
        ]);
    }

    /** The patient named by `?patient=`: one of the facility's, not blocked, with an open request (R4.2.5). */
    private function openedPatient(): ?Patient
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $patient = request()->query('patient');

        if ($staff === null || ! is_string($patient) || ! ctype_digit($patient)) {
            return null;
        }

        $found = Patient::query()->forFacility($staff->bsf_verified_id)->find((int) $patient);

        return $found !== null && app(CrossmatchPatientFinder::class)->patientBlocker($found) === null ? $found : null;
    }

    /** The patient of the request the unit is reserved for, when the unit can be crossmatched with them. */
    private function reservedPatientId(): ?string
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $unit = $this->unit();
        $patient = $staff === null || $unit === null ? null : app(CrossmatchPatientFinder::class)->reservedFor($staff, $unit);

        return $patient === null ? null : (string) $patient->getKey();
    }

    /** The unit named by `?unit=`, if this staff member may crossmatch it now. */
    private function openedUnit(): ?BloodUnit
    {
        $serial = request()->query('unit');

        if (! is_string($serial) || $serial === '') {
            return null;
        }

        $unit = BloodUnit::query()->find($serial);

        if ($unit === null || ! (Filament::auth()->user()?->can('recordCrossmatch', $unit) ?? false)) {
            return null;
        }

        // R4.2.8: a unit past its expiration is settled first, and then no longer crossmatchable.
        app(BloodUnitExpiry::class)->settle($unit);

        return $unit->fresh()->status === BloodUnitStatus::Stored ? $unit->fresh() : null;
    }

    /** From a unit's page: the sidebar's trail and the unit, by its short code. From a patient's: the patient, under Patients. */
    public function hasResourceBreadcrumbs(): bool
    {
        return $this->unitSerial !== null;
    }

    protected function parentBreadcrumbs(): ?array
    {
        return $this->fromPatientId === null ? null : ['Other People', PatientResource::getUrl('index') => 'Patients'];
    }

    protected function recordBreadcrumb(): ?array
    {
        if ($this->unitSerial !== null) {
            return [BloodUnitResource::getUrl('view', ['record' => $this->unitSerial]) => ShortCode::of($this->unitSerial)];
        }

        $patient = $this->patient();

        return $patient === null ? null : [PatientResource::getUrl('view', ['record' => $patient->getKey()]) => $patient->name];
    }

    /** The unit the page was opened for, or the one chosen in the first step. */
    private function unit(): ?BloodUnit
    {
        $serial = $this->unitSerial ?? ((array) ($this->data['units'] ?? []))[0] ?? null;

        return is_string($serial) && $serial !== '' ? BloodUnit::query()->find($serial) : null;
    }

    /** The patient the page was opened for, or the one chosen in the first step. */
    private function patient(): ?Patient
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $id = $this->fromPatientId ?? ($this->data['patient_id'] ?? null);

        return $staff === null || ! filled($id) || ! ctype_digit((string) $id)
            ? null
            : Patient::query()->forFacility($staff->bsf_verified_id)->find((int) $id);
    }

    /** The first step of a page opened from a patient: the one unit to crossmatch, chosen as in a batch. */
    private function unitStep(): Step
    {
        return Step::make('Unit')
            ->description('The unit to crossmatch')
            ->schema([
                $this->heading('Unit', 'Choose the unit, or scan it or type its number. Only one can be chosen.'),

                ViewField::make('units')
                    ->hiddenLabel()
                    ->view('filament.forms.unit-scanner')
                    ->viewData(fn (): array => $this->unitPickerData())
                    ->default([])
                    ->required()
                    ->rules(['array', 'max:1'])
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        $serial = ((array) $value)[0] ?? null;
                        $staff = Filament::auth()->user()?->bsfStaffAccount;
                        $patient = $this->patient();

                        if ($serial !== null && ($staff === null || $patient === null || app(CrossmatchPatientFinder::class)->findUnit($staff, $patient, (string) $serial) === null)) {
                            $fail('That unit cannot be crossmatched with this patient. Choose another.');
                        }
                    })
                    ->validationMessages(['required' => 'Choose the unit to crossmatch.', 'max' => 'Only one unit can be crossmatched at a time.']),
            ]);
    }

    /**
     * What the unit box draws: the patient's units that can be chosen, the unit that starts chosen, and the box's single-choice mode.
     *
     * @return array<string, mixed>
     */
    private function unitPickerData(): array
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $patient = $this->patient();
        $finder = app(CrossmatchPatientFinder::class);
        $page = $staff === null || $patient === null ? ['cards' => [], 'total' => 0] : $finder->unitCards($staff, $patient);
        $chosen = array_values(array_filter(array_map('strval', (array) ($this->data['units'] ?? []))));

        return [
            'note' => $patient === null ? null : 'For '.$patient->name.'. The units that fit one of their open requests are listed; a number typed or scanned is looked for among all the stored units.',
            'initial' => $patient === null ? [] : collect($chosen)
                ->map(fn (string $serial): ?BloodUnit => BloodUnit::query()->find($serial))
                ->filter()
                ->map(fn (BloodUnit $unit): array => $finder->card($patient, $unit))
                ->values()
                ->all(),
            'compatible' => collect($page['cards'])->reject(fn (array $card): bool => in_array($card['serial'], $chosen, true))->values()->all(),
            'total' => max(0, $page['total'] - count(array_intersect($chosen, array_column($page['cards'], 'serial')))),
            'label' => 'Units that fit from request(s)',
            'signature' => 'crossmatch|'.$this->fromPatientId,
            'single' => true,
            'title' => 'Chosen unit',
            'scanLabel' => 'Choose unit',
            'emptyText' => 'No unit chosen yet.',
            'listEmptyText' => 'No stored unit of this facility fits an open request of this patient. A unit can still be found by typing or scanning its number.',
            'resetInline' => false,
        ];
    }

    /**
     * One page of the units the patient can be crossmatched with, from the offset, as the box asks while someone searches and for more
     * cards. It only reads.
     *
     * @param  list<string>  $added
     * @return array{cards: list<array<string, mixed>>, total: int}
     */
    public function openUnits(int $offset = 0, string $search = '', array $added = []): array
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $patient = $this->patient();

        return $staff === null || $patient === null
            ? ['cards' => [], 'total' => 0]
            : app(CrossmatchPatientFinder::class)->unitCards($staff, $patient, $search, $offset, array_map('strval', $added));
    }

    /**
     * The one scan's answer, for the box: whether the number is a stored unit of this facility that can be crossmatched with the
     * patient, and what to show of it. A number that is a DIN asks for its product code first.
     *
     * @param  array<int, mixed>  $scanned
     * @return array<string, mixed>
     */
    public function checkScan(string $mode, ?string $serial, ?string $din, ?string $product, array $scanned = []): array
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $patient = $this->patient();

        if ($staff === null || $patient === null) {
            return ['ok' => false, 'reason' => 'No patient to crossmatch with.'];
        }

        $rules = app(BatchUnitRules::class);
        $facility = (int) $staff->bsf_verified_id;
        $unit = $rules->find($facility, $mode === 'serial' ? $serial : null, $mode === 'label' ? $din : null, $mode === 'label' ? $product : null);

        // A number that is a DIN names several units until its product code is given (R8.1).
        if ($unit === null && $mode === 'serial' && $rules->dinKnown($facility, (string) $serial)) {
            return ['ok' => false, 'needsProduct' => true, 'reason' => ''];
        }

        if ($unit === null) {
            return ['ok' => false, 'reason' => 'No unit with that number is held by this facility.'];
        }

        $finder = app(CrossmatchPatientFinder::class);
        $reason = $finder->notStoredReason($staff, $unit) ?? $finder->blocker($patient, $unit);

        if ($reason !== null) {
            return ['ok' => false, 'reason' => $reason];
        }

        return ['ok' => true, 'unit' => $finder->card($patient, $unit)];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Wizard::make(array_values(array_filter([
                        $this->unitSerial === null ? $this->unitStep() : null,
                        $this->fromPatientId === null ? $this->patientStep() : null,
                        $this->resultStep(),
                    ])))
                        // Enter inside a field must not submit the whole form.
                        ->extraAlpineAttributes([
                            'x-on:keydown.enter' => 'if ($event.target.matches(\'input:not([type=checkbox]):not([type=radio])\')) { $event.preventDefault() }',
                        ])
                        ->nextAction(fn (Action $action): Action => $action->extraAttributes(['class' => 'wizard-next']))
                        // A result cannot be taken back, so Record result asks first, in the browser, with the
                        // result that was chosen; confirming submits the form.
                        ->submitAction(new HtmlString(Blade::render(<<<'BLADE'
                            <x-filament::button type="button" size="sm" x-on:click="$dispatch('open-modal', { id: 'confirm-crossmatch' })">Record result</x-filament::button>
                            <x-filament::modal id="confirm-crossmatch" width="md">
                                <x-slot name="heading">Record this result?</x-slot>
                                <x-slot name="description">
                                    This unit will be recorded as
                                    <strong x-text="$wire.data.result === 'PASSED' ? 'compatible' : 'incompatible'"></strong>
                                    with this patient. It cannot be changed afterwards.
                                </x-slot>
                                <x-slot name="footerActions">
                                    <x-filament::button type="submit" size="sm" x-on:click="$dispatch('close-modal', { id: 'confirm-crossmatch' })">Record result</x-filament::button>
                                    <x-filament::button type="button" color="gray" size="sm" x-on:click="$dispatch('close-modal', { id: 'confirm-crossmatch' })">Cancel</x-filament::button>
                                </x-slot>
                            </x-filament::modal>
                            BLADE))),
                ])
                    ->livewireSubmitHandler('submit'),
            ])
            ->statePath('data');
    }

    private function patientStep(): Step
    {
        return Step::make('Patient')
            ->description('The patient to crossmatch with')
            ->schema([
                $this->heading('Patient', 'The patient to crossmatch with'),

                Html::make(fn (): HtmlString => new HtmlString('<p style="font-size: 0.875rem;">'.e($this->unitLine()).'</p>')),

                // One search field over the facility's own patients, with no way to add one: a request names its patient, and
                // adding the request added them. A patient the unit cannot be crossmatched with is listed with the reason.
                Select::make('patient_id')
                    ->label('Patient')
                    ->searchable()
                    ->searchDebounce(400)
                    ->searchPrompt('Type the patient\'s name')
                    ->noSearchResultsMessage('No patient of this facility with that name.')
                    ->placeholder('Search by name')
                    ->getSearchResultsUsing(fn (string $search): array => $this->searchPatients($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => $this->patientLabel($value))
                    ->disableOptionWhen(fn (string $value, string $label): bool => str_contains($label, ' — '))
                    ->required()
                    ->validationMessages(['required' => 'Choose the patient to crossmatch with.']),
            ]);
    }

    private function resultStep(): Step
    {
        $unit = $this->unit();
        // The patient of the request the unit is linked to, whose crossmatch an incompatible result unlinks.
        $linkedTo = (string) ($unit?->request_id === null ? '' : BloodRequest::query()->whereKey($unit->request_id)->value('patient_id'));
        // The patient is fixed when the page was opened from theirs: the warning then stands or not with the unit chosen.
        $linkedWhen = $this->fromPatientId !== null
            ? ($linkedTo !== '' && (int) $linkedTo === $this->fromPatientId ? "\$get('result') === 'FAILED'" : 'false')
            : ($linkedTo === '' ? 'false' : "\$get('result') === 'FAILED' && \$get('patient_id') === ".Js::from($linkedTo));

        return Step::make('Result')
            ->description('What the crossmatch found')
            ->schema([
                $this->heading('Result', 'What the crossmatch found'),

                Html::make(fn (): HtmlString => new HtmlString('<p style="font-size: 0.875rem;">'.e($this->pairLine()).'</p>')),

                // Starts on Compatible, the usual result; the confirmation names whichever is chosen.
                Radio::make('result')
                    ->label('Result')
                    ->options(['PASSED' => 'Compatible', 'FAILED' => 'Incompatible'])
                    ->default('PASSED')
                    ->inline()
                    ->inlineLabel(false)
                    ->required()
                    ->validationMessages(['required' => 'Choose the result.']),

                Text::make('An incompatible result means this unit can never be linked to any request of this patient.')
                    ->color('warning')
                    ->visibleJs("\$get('result') === 'FAILED'"),
                Text::make('This unit is linked to a request of this patient. An incompatible result unlinks it and reopens the slot.')
                    ->color('warning')
                    ->visibleJs($linkedWhen),

                ...($unit === null ? [] : BloodUnitWhenFields::make($unit)),

                Textarea::make('notes')
                    ->label('Notes')
                    ->rows(2)
                    ->maxLength(2000),

            ]);
    }

    /** @return array<string, string> */
    private function searchPatients(string $search): array
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $unit = $this->unit();

        return $staff === null || $unit === null ? [] : app(CrossmatchPatientFinder::class)->search($staff, $unit, $search);
    }

    private function patientLabel(mixed $value): ?string
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $unit = $this->unit();

        return $staff === null || $unit === null || ! filled($value) ? null : app(CrossmatchPatientFinder::class)->labelOf($staff, $unit, $value);
    }

    /** The name of the step, in the body: the step tracker is hidden, as in the other wizards. */
    private function heading(string $title, string $description): Html
    {
        return Html::make(new HtmlString(
            '<div><h2 style="font-size: 1rem; font-weight: 600; line-height: 1.5rem;">'.e($title).'</h2>'
                .'<p style="font-size: 0.875rem; opacity: 0.7;">'.e($description).'</p></div>',
        ));
    }

    /** The unit being crossmatched: its short code, blood type and component. */
    private function unitLine(): string
    {
        $unit = $this->unit();

        if ($unit === null) {
            return '';
        }

        $component = BloodComponent::tryFrom((string) $unit->component)?->getLabel() ?? (string) $unit->component;

        return 'Unit '.ShortCode::of((string) $unit->getKey()).' · '.$unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-').' · '.$component;
    }

    /** The pairing the result is for, once the unit and the patient are known. */
    private function pairLine(): string
    {
        $patient = $this->patient();

        return $patient === null ? $this->unitLine() : $this->unitLine().' with '.$patient->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label(fn (): string => $this->fromPatientId !== null ? 'Back to the patient' : 'Back to the unit')
                ->link()
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(fn (): string => match (true) {
                    $this->fromPatientId !== null => PatientResource::getUrl('view', ['record' => $this->fromPatientId]),
                    $this->unitSerial === null => BloodUnitResource::getUrl(),
                    default => BloodUnitResource::getUrl('view', ['record' => $this->unitSerial]),
                }),
        ];
    }

    public function submit(): void
    {
        $data = $this->form->getState();
        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $unit = $this->unit();

        if ($staff === null || $unit === null) {
            throw new \LogicException('No unit or BSF staff account is available for this crossmatch.');
        }

        // The field that carries a refusal: the unit when the page was opened from a patient, the patient when from a unit.
        $field = $this->fromPatientId !== null ? 'data.units' : 'data.patient_id';

        if (! (Filament::auth()->user()?->can('recordCrossmatch', $unit) ?? false)) {
            $this->addError($field, 'This unit can no longer be crossmatched by you. Choose another.');

            return;
        }

        $patientId = $this->fromPatientId ?? ($data['patient_id'] ?? null);
        $patient = filled($patientId) ? app(CrossmatchPatientFinder::class)->find($staff, $unit, (string) $patientId) : null;

        if ($patient === null) {
            $this->addError($field, $this->fromPatientId !== null ? 'That unit can no longer be crossmatched with this patient. Choose another.' : 'That patient can no longer be crossmatched with this unit. Choose another.');

            return;
        }

        $passed = ($data['result'] ?? null) === 'PASSED';

        try {
            app(RecordCrossmatchResultAction::class)->handle(
                $unit,
                (int) $patient->getKey(),
                (string) $data['result'],
                $staff,
                notes: $data['notes'] ?? null,
                occurredAt: BloodUnitWhenFields::stated($data),
            );
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $name => $messages) {
                $this->addError(in_array($name, ['notes', 'occurred_at'], true) ? 'data.'.$name : $field, (string) collect($messages)->first());
            }

            return;
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title('The crossmatch was not recorded')->body($exception->getMessage())->send();

            return;
        }

        Notification::make()->success()
            ->title($passed ? 'Crossmatch recorded: compatible' : 'Crossmatch recorded: incompatible')
            ->send();

        $this->redirect($this->fromPatientId !== null
            ? PatientResource::getUrl('view', ['record' => $this->fromPatientId])
            : BloodUnitResource::getUrl('view', ['record' => $unit->getKey()]));
    }
}
