<?php

namespace App\Filament\Concerns;

use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\DonationAttempts\DonationStageForms;
use App\Filament\Forms\Components\ComponentChoice;
use App\Filament\Forms\Components\FacilityPicker;
use App\Filament\Forms\OptionCards;
use App\Filament\Forms\PersonNameInput;
use App\Models\BloodServiceFacility;
use App\Services\BloodRequests\OpenRequestFinder;
use App\Services\Donations\DonationTargetService;
use App\Support\BloodDropIcon;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Wizard\Step;
use Illuminate\Support\HtmlString;

/**
 * R4.1, R5.2: where a donation goes, as the steps both wizards that ask it share (Record donation attempt, Change
 * target): the target cards, the open request picked from a list, the facility whose stock it is for, and an unverified
 * facility's paper request. A page says what the donor's known blood type is, which target is already the donation's
 * (marked, and not offered again when there is nothing to vary), and which request is the current one.
 */
trait BuildsDonationTargetSteps
{
    use PicksOpenRequests;

    /**
     * The donor's blood type when it is known: [type, Rh factor]. On their record, or found at this attempt's screening.
     *
     * @return array{0: string, 1: string}|null
     */
    abstract protected function knownBloodType(): ?array;

    /**
     * What the target steps start on (a form's fill leaves the fields' own defaults out): the request card, the first
     * facility, the blood processed to components, any blood type, and a paper request for whole blood on the first
     * blood type. The facility of a paper request is chosen, since there may be no unverified facility yet.
     *
     * @return array<string, mixed>
     */
    protected function targetDefaults(): array
    {
        return [
            'target' => 'request',
            'walkin_intended_bsf_id' => array_key_first(app(DonationTargetService::class)->walkinDestinationOptions()),
            'walkin_collection_path' => BloodUnitStatus::Processing->value,
            'walkin_blood_group' => 'ANY',
            'paper_components' => ComponentChoice::DEFAULT,
            'paper_blood_group' => array_key_first(DonationStageForms::BLOOD_GROUPS),
        ];
    }

    /** Whether the page opened with a request already chosen, which the request picker then keeps (a request's page leads here). */
    protected function keepsRequestChoice(): bool
    {
        return false;
    }

    /** A line above the target cards, for a page that has something to say about the target the donation has. */
    protected function targetNotice(): ?string
    {
        return null;
    }

    /**
     * Notes on the target cards, by card, for a page that already has a target: `['inventory' => ['note' => 'Current',
     * 'disabled' => true]]`.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function targetCardMarks(): array
    {
        return [];
    }

    protected function targetStep(): Step
    {
        return Step::make('Target')
            ->description('Where the donation goes')
            ->schema([
                $this->heading('Target', 'Where the donation goes'),

                ...($this->targetNotice() === null ? [] : [Text::make($this->targetNotice())->color('warning')]),

                OptionCards::make('target')
                    ->label('Donation goes to')
                    ->cards(array_replace_recursive([
                        'request' => [
                            'label' => 'A blood request',
                            'description' => 'Collected for a request that is open',
                            'icon' => 'heroicon-o-clipboard-document-list',
                        ],
                        'inventory' => [
                            'label' => 'This blood bank\'s inventory',
                            'description' => 'Kept in stock here',
                            // The droplet the Blood units sidebar item uses.
                            'icon' => BloodDropIcon::outline(),
                        ],
                        'other_facility' => [
                            'label' => 'Another facility\'s stock',
                            'description' => 'Collected here, intended for a verified or unverified facility',
                            'icon' => 'heroicon-o-arrows-right-left',
                        ],
                        'unverified_request' => [
                            'label' => 'An unverified facility\'s paper request',
                            'description' => 'Collected for a patient the request names',
                            'icon' => 'heroicon-o-document-text',
                        ],
                    ], $this->targetCardMarks()))
                    ->default('request')
                    ->required(),
            ]);
    }

    /**
     * R4.1: the open blood request the donation is for, picked from a list because the donor may not have its
     * reference. A donor whose blood type is on record is offered the requests asking for it; any other donor, every
     * open request, since their type is found at initial screening.
     */
    protected function requestStep(): Step
    {
        return Step::make('Request')
            ->description('The open request it is for')
            ->visible(fn (): bool => ($this->data['target'] ?? null) === 'request')
            ->schema([
                $this->heading('Request', 'The open request it is for'),

                ViewField::make('request_id')
                    ->label('Blood request')
                    ->view('filament.forms.request-picker')
                    ->viewData(fn (): array => [
                        ...$this->requestPickerData(),
                        'keep' => $this->keepsRequestChoice(),
                        'note' => $this->donorHasBloodType()
                            ? 'Only requests of exactly this donor\'s blood type and Rh factor are listed, because it is on record.'
                            : 'This donor\'s blood type is not on record, so every open request is listed. At initial screening the type is fixed to the request\'s: if the donor\'s result is different, the donor is told and the target is changed first.',
                    ])
                    ->required(fn (): bool => ($this->data['target'] ?? null) === 'request')
                    ->validationMessages(['required' => 'Choose the blood request the donation is for.'])
                    // B185: a request chosen before the person changed is checked again here, not only at the submit.
                    ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                        if (($this->data['target'] ?? null) === 'request' && filled($value) && ! $this->requestIsOffered($value)) {
                            $fail($this->donorHasBloodType()
                                ? 'That request is not for this donor\'s blood type. Choose another.'
                                : 'That blood request is not open for a donation any more. Choose another.');
                        }
                    }),
            ]);
    }

    /** Whether the request is still one the picker would list, with what the page narrows it by now. */
    protected function requestIsOffered(mixed $id): bool
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if ($staff === null) {
            return false;
        }

        [$type, $rhFactor, $component] = $this->requestNarrowing();

        return app(OpenRequestFinder::class)->find($staff, (string) $id, $type, $rhFactor, $component) !== null;
    }

    /** @return array{0: string|null, 1: string|null, 2: string|null} */
    protected function requestNarrowing(): array
    {
        $known = $this->knownBloodType();

        return $known === null ? [null, null, null] : [$known[0], $known[1], null];
    }

    /**
     * R4.1: what another facility wants of a donation made for it: which facility, how the blood is kept,
     * and the blood type (not asked of a donor who already has one on record). Shown only for that target.
     * Everything the donation produces is for that facility's stock, so no component is asked for.
     */
    protected function facilityStep(): Step
    {
        return Step::make('Facility')
            ->description('Who it is for and how it is kept')
            ->visible(fn (): bool => ($this->data['target'] ?? null) === 'other_facility')
            ->schema([
                $this->heading('Facility', 'Who the donation is for, and what they want'),

                // Searched on the server, which the near spellings and adding a facility in place need.
                FacilityPicker::destination('walkin_intended_bsf_id')
                    ->required()
                    ->validationMessages(['required' => 'Choose the facility the donation is for.']),

                Radio::make('walkin_collection_path')
                    ->label('The blood will be')
                    ->options([
                        BloodUnitStatus::Processing->value => 'Processed to components',
                        BloodUnitStatus::Quarantined->value => 'Kept as whole blood',
                    ])
                    ->default(BloodUnitStatus::Processing->value)
                    ->required(),

                // Not asked when the donor's blood type is on record: the unit will be that type.
                Select::make('walkin_blood_group')
                    ->label('Blood type wanted')
                    ->options(['ANY' => 'Donor\'s blood type'] + DonationStageForms::BLOOD_GROUPS)
                    ->default('ANY')
                    ->selectablePlaceholder(false)
                    ->visible(fn (): bool => ! $this->donorHasBloodType())
                    ->required(fn (): bool => ! $this->donorHasBloodType()),
            ]);
    }

    /**
     * R4.1/R5.2: an unverified facility's paper request: the facility, the patient it is for, the blood type (the donor's
     * own when it is on record) and what it asks for. Each component asked for becomes a slot that only this donation
     * can fill; a slot the donation does not yield is cancelled. Shown only for that target.
     */
    protected function paperRequestStep(): Step
    {
        return Step::make('Paper request')
            ->description('The unverified facility\'s request')
            ->visible(fn (): bool => ($this->data['target'] ?? null) === 'unverified_request')
            ->schema([
                $this->heading('Paper request', 'The request the unverified facility made on paper'),

                // Searched on the server, which the near spellings and adding a facility in place need.
                FacilityPicker::destination('paper_facility_id', unverifiedOnly: true)
                    ->label('Unverified facility')
                    ->required()
                    ->validationMessages(['required' => 'Choose the unverified facility whose request this is.']),

                // R5.1: typed, and kept on the request only. The physician is the unverified facility's, so this is not
                // this facility's personnel list.
                PersonNameInput::make('physician')->label('Physician')->required()->maxLength(255),

                PersonNameInput::make('patient_name')->label('Patient name')
                    ->helperText('First, middle and last name, e.g. MARIA SANTOS CRUZ.')
                    ->required()
                    ->maxLength(255),

                Select::make('paper_blood_group')
                    ->label('Blood type asked for')
                    ->options(DonationStageForms::BLOOD_GROUPS)
                    ->default(array_key_first(DonationStageForms::BLOOD_GROUPS))
                    ->selectablePlaceholder(false)
                    ->visible(fn (): bool => ! $this->donorHasBloodType())
                    ->required(fn (): bool => ! $this->donorHasBloodType()),

                Text::make('The donor\'s blood type is on record, so the request is made for it.')
                    ->color('gray')
                    ->visible(fn (): bool => $this->donorHasBloodType()),

                ComponentChoice::make('paper_components', 'The request asks for'),
            ]);
    }

    /** Whether the donor's blood type is already known: on their record, or found at this attempt's screening. */
    protected function donorHasBloodType(): bool
    {
        return $this->knownBloodType() !== null;
    }

    /**
     * The name of the step, in the body. The step tracker is hidden, because the steps
     * a person does not need drop out and it would change under the staff's eyes.
     */
    protected function heading(string $title, string $description): Html
    {
        return Html::make(new HtmlString(
            '<div><h2 style="font-size: 1rem; font-weight: 600; line-height: 1.5rem;">'.e($title).'</h2>'
                .'<p style="font-size: 0.875rem; opacity: 0.7;">'.e($description).'</p></div>',
        ));
    }

    protected function targetLine(): string
    {
        return match ($this->data['target'] ?? 'inventory') {
            'other_facility' => 'Another facility\'s stock',
            'request' => 'A blood request',
            'unverified_request' => 'An unverified facility\'s paper request',
            default => 'This blood bank\'s inventory',
        };
    }

    /**
     * What the review adds for another facility's stock: the facility, how the blood is kept and the blood type.
     *
     * @return array<string, string>
     */
    protected function targetDetails(): array
    {
        if (($this->data['target'] ?? 'inventory') === 'request') {
            return ['Request' => $this->selectedRequestLine()];
        }

        if (($this->data['target'] ?? 'inventory') === 'unverified_request') {
            return $this->paperRequestDetails();
        }

        if (($this->data['target'] ?? 'inventory') !== 'other_facility') {
            return [];
        }

        $facility = app(DonationTargetService::class)->walkinDestinationOptions()[$this->data['walkin_intended_bsf_id'] ?? null] ?? '—';
        $details = [
            'Facility' => $facility,
            'The blood will be' => (($this->data['walkin_collection_path'] ?? BloodUnitStatus::Processing->value) === BloodUnitStatus::Quarantined->value)
                ? 'Kept as whole blood'
                : 'Processed to components',
        ];

        if (! $this->donorHasBloodType()) {
            $group = $this->data['walkin_blood_group'] ?? 'ANY';
            $details['Blood type wanted'] = $group === 'ANY' ? 'Donor\'s blood type' : $group;
        }

        return $details;
    }

    /**
     * What the review adds for an unverified facility's paper request: the facility, the patient, the blood type and
     * what the request asks for.
     *
     * @return array<string, string>
     */
    protected function paperRequestDetails(): array
    {
        $facility = filled($this->data['paper_facility_id'] ?? null)
            ? BloodServiceFacility::query()->find((int) $this->data['paper_facility_id'])?->display_name
            : null;
        $patient = trim((string) ($this->data['patient_name'] ?? ''));

        $known = $this->knownBloodType();
        $bloodType = $known !== null
            ? $known[0].($known[1] === 'POSITIVE' ? '+' : '-')
            : (string) ($this->data['paper_blood_group'] ?? '—');

        return [
            'Facility' => $facility ?? '—',
            'Physician' => trim((string) ($this->data['physician'] ?? '')) ?: '—',
            'Patient' => $patient !== '' ? $patient : '—',
            'Blood type asked for' => $bloodType,
            'Asks for' => $this->componentsLine($this->data['paper_components'] ?? []),
        ];
    }

    /**
     * @param  array<int|string, mixed>  $components
     */
    protected function componentsLine(array $components): string
    {
        $labels = collect(BloodComponent::options())->only(app(DonationTargetService::class)->wantedComponents($components))->values();

        return $labels->isEmpty() ? '—' : $labels->implode(', ');
    }

    /** The request chosen, as the review names it: who it is for, its blood type and what is still needed. */
    protected function selectedRequestLine(): string
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $id = $this->data['request_id'] ?? null;

        if ($staff === null || blank($id)) {
            return '—';
        }

        [$type, $rhFactor] = $this->requestNarrowing();
        $finder = app(OpenRequestFinder::class);
        $request = $finder->find($staff, (string) $id, $type, $rhFactor, null);

        return $request === null ? '—' : $finder->label($request, $staff);
    }
}
