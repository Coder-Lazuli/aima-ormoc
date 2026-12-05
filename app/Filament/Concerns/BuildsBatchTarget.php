<?php

namespace App\Filament\Concerns;

use App\Filament\Facility\Resources\DonationAttempts\DonationStageForms;
use App\Filament\Forms\Components\FacilityPicker;
use App\Filament\Forms\OptionCards;
use App\Filament\Forms\PersonNameInput;
use App\Models\BloodRequest;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BatchRequestRules;
use App\Services\BloodUnits\BatchUnitRules;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;

/**
 * What a new batch is for, as form fields: another facility's stock, another facility's published request (picked from a list,
 * PicksOpenRequests) or an unverified facility's paper request, with the destination each needs. Create batch and Move units
 * (to a new batch) both ask it, and both check it the same way.
 *
 * The page gives the helpers below, and uses PicksOpenRequests.
 */
trait BuildsBatchTarget
{
    abstract protected function staff(): BsfStaffAccount;

    abstract protected function rules(): BatchUnitRules;

    abstract protected function requestFor(mixed $id): ?BloodRequest;

    abstract protected function isOwn(BloodRequest $request): bool;

    /**
     * The choice of what the batch is for. The choice stays in the browser; when `$clearsUnits` the scans are cleared, as the
     * kinds take different units.
     */
    protected function batchKindField(bool $clearsUnits = true): OptionCards
    {
        $field = OptionCards::make('kind')
            ->label('The batch is for')
            ->cards([
                'facility' => [
                    'label' => 'Another facility\'s stock',
                    'description' => 'In a batch for the facility',
                    'icon' => 'heroicon-o-building-office-2',
                ],
                'request' => [
                    'label' => 'A Network Request',
                    'description' => 'Fills an open slot of another facility\'s published request',
                    'icon' => 'heroicon-o-clipboard-document-list',
                ],
                'paper' => [
                    'label' => 'An unverified facility\'s paper request',
                    'description' => 'For a patient the request names',
                    'icon' => 'heroicon-o-document-text',
                ],
            ])
            ->default('facility')
            ->square()
            ->required();

        return $clearsUnits ? $field->afterStateUpdatedJs("\$set('units', [])") : $field;
    }

    /**
     * Who receives the units: the facility, or for a paper request the unverified facility, the physician and the patient, one
     * group for each kind.
     *
     * @param  bool  $clearsUnits  a new destination starts the units again (Create batch)
     * @param  Closure|null  $active  `fn (Get $get): bool`: whether the fields count at all, for a page that asks them only on a choice
     * @return list<Group>
     */
    protected function batchTargetGroups(bool $clearsUnits = true, ?Closure $active = null): array
    {
        $active ??= fn (Get $get): bool => true;
        $clear = fn ($field) => $clearsUnits ? $field->afterStateUpdatedJs("\$set('units', [])") : $field;

        return [
            Group::make([
                $clear(FacilityPicker::destination('destination_bsf_id'))
                    ->helperText('The units stay here and stay in stock until a courier takes the batch. Setting them aside tells the facility, when it is verified, that units are coming.')
                    ->required(fn (Get $get): bool => $active($get) && ($get('kind') ?? 'facility') === 'facility')
                    ->validationMessages(['required' => 'Choose the facility that will receive the units.'])
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $active): void {
                        $reason = filled($value) && $active($get) && ($get('kind') ?? 'facility') === 'facility'
                            ? $this->rules()->destinationRefusal((int) $value, $this->staff())
                            : null;

                        if ($reason !== null) {
                            $fail($reason);
                        }
                    }),
            ])->visibleJs("\$get('kind') === 'facility'"),

            // R4.2.10, R5.2: another facility's published open request, picked from a list. The choice stays in the browser.
            Group::make([
                $clear(ViewField::make('request_id')
                    ->label('Network request')
                    ->view('filament.forms.request-picker')
                    ->viewData(fn (): array => [
                        ...$this->requestPickerData(),
                        'only' => 'network',
                        'note' => 'Another facility\'s published request takes the units in a batch for it. Each unit takes the first open slot of its component. Units for your own request are added on its page.',
                        'keep' => filled($this->data['request_id'] ?? null),
                    ]))
                    ->required(fn (Get $get): bool => $active($get) && $get('kind') === 'request')
                    ->validationMessages(['required' => 'Choose the request the batch is for.'])
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $active): void {
                        if (! filled($value) || ! $active($get) || $get('kind') !== 'request') {
                            return;
                        }

                        $request = $this->requestFor($value);
                        $reason = match (true) {
                            $request === null => 'That blood request is not one your facility can act on.',
                            $this->isOwn($request) => 'Your own request takes units straight onto its open slots: use Manage units on its page.',
                            default => app(BatchRequestRules::class)->requestRefusal($request, $this->staff()),
                        };

                        if ($reason !== null) {
                            $fail($reason);
                        }
                    }),
            ])->visibleJs("\$get('kind') === 'request'"),

            // R5.1: an unverified facility's paper request is made with its batch, for one patient: the facility, the
            // physician (typed, the outside facility's), the patient and the blood type the paper asks for.
            Group::make([
                FacilityPicker::destination('paper_facility_id', unverifiedOnly: true)
                    ->label('Unverified facility')
                    ->helperText('The request is made for the blood type asked for below, with a slot for each unit. A paper request is made with its own new batch and cannot be added to afterwards.')
                    ->required(fn (Get $get): bool => $active($get) && $get('kind') === 'paper')
                    ->validationMessages(['required' => 'Choose the unverified facility whose request this is.']),

                PersonNameInput::make('physician')->label('Physician')
                    ->required(fn (Get $get): bool => $active($get) && $get('kind') === 'paper')->maxLength(255),

                PersonNameInput::make('patient_name')->label('Patient name')
                    ->helperText('First, middle and last name, e.g. MARIA SANTOS CRUZ.')
                    ->required(fn (Get $get): bool => $active($get) && $get('kind') === 'paper')->maxLength(255),

                // The paper's blood type decides which units are offered, so a new one starts the units again.
                $clear(Select::make('paper_blood_group'))
                    ->label('Blood type asked for')
                    ->helperText('Any number of stored units of this blood type, of any component, can be reserved for the request.')
                    ->options(DonationStageForms::BLOOD_GROUPS)
                    ->default(array_key_first(DonationStageForms::BLOOD_GROUPS))
                    ->selectablePlaceholder(false)
                    ->required(fn (Get $get): bool => $active($get) && $get('kind') === 'paper'),
            ])->visibleJs("\$get('kind') === 'paper'"),
        ];
    }
}
