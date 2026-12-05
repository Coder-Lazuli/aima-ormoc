<?php

namespace App\Filament\Facility\Resources\DonationAttempts;

use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Filament\Forms\DateTimeFields;
use App\Filament\Forms\PersonnelSelect;
use App\Models\BloodRequest;
use App\Models\DonationAttempt;
use App\Services\Donations\BloodRequestSlotMatcher;
use App\Services\Donations\CollectionOptions;
use App\Services\Donations\DonationTargetService;
use App\Services\FacilityPersonnelDirectory;
use App\Support\DonationStageRules;
use App\Support\DonorVitals;
use App\Support\StorageTemperatureInputs;
use Filament\Facades\Filament;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;

/**
 * R4.1: what the attempt's page asks for at each stage, in one place.
 *
 * The page offers one "Record" action, whose heading and fields are the stage the attempt is
 * standing on, so staff are asked only for what the donor is up to now. The stage a status
 * leads to, the fields it takes, and what the collection is decided against are stated here
 * and nowhere else. The write itself is `RecordDonationStageAction`, unchanged.
 */
final class DonationStageForms
{
    /** The result recorded from a waiting status, or null when the attempt is not waiting. */
    public static function actionFor(DonationAttemptStatus $status): ?DonationAction
    {
        return match ($status) {
            DonationAttemptStatus::WaitingInterview => DonationAction::PassedInterview,
            DonationAttemptStatus::WaitingExamination => DonationAction::PassedPhysicalExamination,
            DonationAttemptStatus::WaitingCheckup => DonationAction::PassedCheckup,
            DonationAttemptStatus::WaitingInitialScreening => DonationAction::PassedInitialScreening,
            DonationAttemptStatus::WaitingPhlebotomy => DonationAction::Donated,
            default => null,
        };
    }

    public static function label(DonationAttemptStatus $status): string
    {
        return match ($status) {
            DonationAttemptStatus::WaitingInterview => 'Record interview',
            DonationAttemptStatus::WaitingExamination => 'Record physical examination',
            DonationAttemptStatus::WaitingCheckup => 'Record checkup',
            DonationAttemptStatus::WaitingInitialScreening => 'Record initial screening',
            DonationAttemptStatus::WaitingPhlebotomy => 'Record collection',
            default => 'Record next',
        };
    }

    /**
     * Everything the "Record" slide-over asks, in order: who did the step, whether it passed or
     * failed, the fields of whichever it was, and when it happened. The person and the time are
     * shared; a failure is the deferral, so its fields are the deferral's.
     *
     * Both sides are on the page and the browser shows the chosen one, with no request. Each side's
     * boxes are required only while it is chosen, and the page sends on only the chosen side.
     *
     * @return array<Component>
     */
    public static function form(DonationAttempt $record): array
    {

        return [
            ...self::personFields($record),

            Radio::make('result')
                ->label('Result')
                ->options(['passed' => 'Passed', 'failed' => 'Failed'])
                // B93: a stage that depends on the target cannot be passed while the request cannot take the blood; it says why.
                ->disableOptionWhen(fn (string $value): bool => $value === 'passed' && self::passBlockedReason($record) !== null)
                ->descriptions(self::passBlockedReason($record) === null ? [] : ['passed' => self::passBlockedReason($record).' Change the target to pass it.'])
                ->default('passed')
                ->inline()
                ->inlineLabel(false)
                ->required()
                // Choosing Failed sends the stage's boxes back to their usual values, so a half-typed or out-of-range value can never block a deferral.
                ->afterStateUpdatedJs("if (\$state === 'failed') { ".self::resetPassedFieldsJs($record).' }'),

            // Both sides are on the page and the browser shows one; each side's boxes are required
            // only while it is the chosen one, so the hidden side never blocks the submit.
            Group::make(self::fields($record))
                ->visibleJs("\$get('result') !== 'failed'"),

            Group::make(DonationAttemptExitActions::deferSchema(self::onFailed()))
                ->visibleJs("\$get('result') === 'failed'"),

            ...self::whenFields($record),
            ...self::afterWhenFields($record),
        ];
    }

    /** The status an attempt waits in for the stage a passed result was recorded from. */
    private static function waitingStatusOf(DonationAction $stage): DonationAttemptStatus
    {
        return match ($stage) {
            DonationAction::PassedInterview => DonationAttemptStatus::WaitingInterview,
            DonationAction::PassedPhysicalExamination => DonationAttemptStatus::WaitingExamination,
            DonationAction::PassedCheckup => DonationAttemptStatus::WaitingCheckup,
            DonationAction::PassedInitialScreening => DonationAttemptStatus::WaitingInitialScreening,
            default => throw new \LogicException("Action {$stage->value} is not a stage that can be corrected."),
        };
    }

    /**
     * R4.1: what the correction form of a passed stage starts with: the values recorded, and the usual starting values of
     * the deferral beside them (the form is the record form's, for a stage already passed).
     *
     * @return array<string, mixed>
     */
    public static function correctionDefaults(DonationAttempt $record, DonationAction $stage): array
    {
        $defaults = ['result' => 'passed', 'when' => 'now', 'severity' => 'TEMPORARY', 'amount' => 3, 'unit' => 'months'];

        foreach (DonationStageRules::correctableFields($stage) as $field) {
            $value = $record->{$field};

            // Who did the step is chosen from the list, so it starts on the person the attempt names.
            if (in_array($field, DonationAttempt::PERSONNEL_COLUMNS, true)) {
                $defaults[$field] = $record->{$field.'_personnel_id'} !== null ? 'p:'.$record->{$field.'_personnel_id'} : null;

                continue;
            }

            if ($field === 'blood_pressure_mmhg') {
                [$systolic, $diastolic] = DonorVitals::parseBloodPressure((string) $value) ?? [null, null];
                $defaults['blood_pressure_systolic'] = $systolic;
                $defaults['blood_pressure_diastolic'] = $diastolic;

                continue;
            }

            // 36.50 as stored reads 36.5 in the box.
            $defaults[$field] = is_numeric($value) ? $value + 0 : $value;
        }

        // B29: the initial screening's blood type is corrected too, starting on what it recorded.
        if ($stage === DonationAction::PassedInitialScreening) {
            $defaults['blood_group'] = self::startingBloodGroup($record, true);
        }

        return $defaults;
    }

    /**
     * R4.1: the form that corrects a stage passed earlier, laid out as the record form is: a Result, then the fields of
     * whichever it is. Passed asks for the stage's values again (who did it and its measurements) under the same limits, and
     * why; Failed is the deferral, with when it is recorded. Both sides are on the page and the browser shows one, as the
     * record form does, and the page sends on only the chosen side.
     *
     * @return array<Component>
     */
    public static function correctionForm(DonationAttempt $record, DonationAction $stage): array
    {
        $status = self::waitingStatusOf($stage);
        $recorded = array_diff_key(self::correctionDefaults($record, $stage), array_flip(['result', 'when', 'severity', 'amount', 'unit']));
        $restoreJs = collect($recorded)
            ->map(fn (mixed $value, string $name): string => '$set('.Js::from($name).', '.Js::from($value).');')
            ->implode(' ');

        return [
            Radio::make('result')
                ->label('Result')
                ->options(['passed' => 'Passed', 'failed' => 'Failed'])
                ->descriptions(['failed' => 'It should not have passed. The donor is deferred and this attempt ends.'])
                ->default('passed')
                ->inline()
                ->inlineLabel(false)
                ->required()
                // Choosing Failed puts the values back as recorded, so a half-typed or out-of-range value can never block a deferral.
                ->afterStateUpdatedJs("if (\$state === 'failed') { ".$restoreJs.' }'),

            Group::make([
                ...self::personFields($record, $status),
                ...self::fields($record, $status, correcting: true),
                Textarea::make('reason')
                    ->label('Why is it being corrected?')
                    ->helperText('Kept in this attempt\'s history with what the values were.')
                    ->rows(3)
                    ->maxLength(2000)
                    ->required(self::onPassed()),
            ])->visibleJs("\$get('result') !== 'failed'"),

            Group::make([
                ...DonationAttemptExitActions::deferSchema(self::onFailed()),
                ...self::whenFields($record),
            ])->visibleJs("\$get('result') === 'failed'"),
        ];
    }

    /** B93: why the waiting stage cannot be passed (the target cannot take the blood), or null. */
    private static function passBlockedReason(DonationAttempt $record): ?string
    {
        return app(DonationTargetService::class)->passBlockedReason($record);
    }

    /** The measurement boxes of the stages that take them, by the stage that is waiting. */
    private const MEASUREMENT_FIELDS = [
        'WAITING_EXAMINATION' => ['blood_pressure_systolic', 'blood_pressure_diastolic', 'temperature_c', 'pulse_rate_bpm', 'weight_kg'],
        'WAITING_INITIAL_SCREENING' => ['hemoglobin'],
    ];

    /** Whether the Passed result is chosen (the default): the stage's own boxes are required only then. */
    private static function onPassed(): \Closure
    {
        return fn (Get $get): bool => ($get('result') ?? 'passed') === 'passed';
    }

    private static function onFailed(): \Closure
    {
        return fn (Get $get): bool => $get('result') === 'failed';
    }

    /** The browser script that empties the stage's own boxes. */
    private static function resetPassedFieldsJs(DonationAttempt $record): string
    {
        $values = match ($record->status) {
            // Back to what the boxes start on, so choosing Passed again finds them as they were.
            DonationAttemptStatus::WaitingExamination, DonationAttemptStatus::WaitingInitialScreening => DonorVitals::startingValues(self::MEASUREMENT_FIELDS[$record->status->value], self::donorSex($record)),
            DonationAttemptStatus::WaitingPhlebotomy => [
                'volume_ml' => BloodComponent::WholeBlood->defaultVolumeMl(),
                'min_temp_c' => BloodComponent::WholeBlood->storageRangeC()[0],
                'max_temp_c' => BloodComponent::WholeBlood->storageRangeC()[1],
                'collection_notes' => null,
            ],
            default => [],
        };

        return collect($values)
            ->map(fn (mixed $value, string $name): string => '$set('.Js::from($name).', '.Js::from($value).');')
            ->implode(' ');
    }

    /**
     * Who did the step. Shared by a pass and a failure.
     *
     * @return array<Component>
     */
    public static function personFields(DonationAttempt $record, ?DonationAttemptStatus $stage = null): array
    {
        return match ($stage ?? $record->status) {
            DonationAttemptStatus::WaitingInterview => [self::person('interviewed_by', 'Interviewed by', $record)],
            DonationAttemptStatus::WaitingExamination => [self::person('examined_by', 'Examined by', $record)],
            DonationAttemptStatus::WaitingCheckup => [self::person('checked_up_by', 'Checked up by', $record)],
            DonationAttemptStatus::WaitingInitialScreening => [self::person('screened_by', 'Screened by', $record)],
            DonationAttemptStatus::WaitingPhlebotomy => [self::person('collected_by', 'Collected by', $record)],
            default => [],
        };
    }

    /**
     * When it happened: now, or earlier (it already happened and is being recorded late).
     *
     * Choosing "earlier" shows the time in the browser and starts it at the earliest it can be,
     * a minute after the attempt's previous event (or now, if that is sooner), so staff move it
     * forward to when it happened rather than guess a time from nothing. It is set again each
     * time "earlier" is chosen. Never in the future and never before the previous event:
     * DonationEventTime refuses both on the server too.
     *
     * @return array<Component>
     */
    public static function whenFields(DonationAttempt $record): array
    {
        $previous = $record->timeline()->whereNotIn('action', DonationAction::logOnlyValues())->orderByDesc('occured_at')->orderByDesc('id')->first()?->occured_at
            ?? $record->started_at;

        $earliest = $previous !== null ? $previous->copy()->startOfMinute()->addMinute() : now()->startOfMinute();

        if ($earliest->greaterThan(now())) {
            $earliest = now()->startOfMinute();
        }

        $drive = $record->from_blood_drive_id !== null ? $record->bloodDrive : null;

        return [
            Radio::make('when')
                ->label('When did this happen?')
                ->options([
                    'now' => 'Now',
                    'earlier' => 'Earlier',
                ])
                ->default('now')
                ->inline()
                ->inlineLabel(false)
                ->afterStateUpdatedJs(
                    "if (\$state === 'earlier') { \$set('occurred_at', ".Js::from($earliest->format('Y-m-d H:i:s')).'); }'
                ),

            DateTimeFields::make('occurred_at')
                ->label('It happened at')
                ->earliest($previous?->copy()->startOfMinute())
                ->latestIsNow()
                ->help(
                    'Give the time if this already happened and is being recorded late.'
                    .($drive !== null ? ' A time outside the hours of '.$drive->venue_name.' is kept on the record as such.' : '')
                )
                ->required(fn (Get $get): bool => $get('when') === 'earlier')
                // Shown in the browser, with no request, and takes no row while hidden.
                ->visibleJs("\$get('when') === 'earlier'"),
        ];
    }

    /**
     * The fields of the stage the attempt is waiting on when it passes (the person is separate).
     *
     * @return array<Component>
     */
    public static function fields(DonationAttempt $record, ?DonationAttemptStatus $stage = null, bool $correcting = false): array
    {
        return match ($stage ?? $record->status) {
            // An interview records only who did it; there is nothing more to ask when it passes.
            DonationAttemptStatus::WaitingInterview => [],
            DonationAttemptStatus::WaitingExamination => [
                Grid::make(2)->schema([
                    // Two numbers with a slash between them; the record keeps "systolic/diastolic".
                    // Each box is checked in the browser as staff leave it (vitals-validate.js), and
                    // again by Filament and by the action when the form is sent.
                    Fieldset::make('Blood pressure (mmHg)')
                        ->schema([
                            TextInput::make('blood_pressure_systolic')
                                ->label('Systolic')->hiddenLabel()->placeholder('120')
                                ->numeric()->integer()->required(self::onPassed())
                                // The slide-over opens with the cursor here, not on the person's name,
                                // which is already filled with the signed-in staff member.
                                ->autofocus()
                                ->minValue(DonorVitals::SYSTOLIC_MMHG[0])->maxValue(DonorVitals::SYSTOLIC_MMHG[1])
                                ->suffix('/')
                                ->extraInputAttributes(self::vitalAttributes('blood_pressure_systolic', DonorVitals::SYSTOLIC_MMHG, integer: true)),
                            TextInput::make('blood_pressure_diastolic')
                                ->label('Diastolic')->hiddenLabel()->placeholder('80')
                                ->numeric()->integer()->required(self::onPassed())
                                ->minValue(DonorVitals::DIASTOLIC_MMHG[0])->maxValue(DonorVitals::DIASTOLIC_MMHG[1])
                                ->suffix('mmHg')
                                ->lt('blood_pressure_systolic')
                                ->extraInputAttributes(self::vitalAttributes('blood_pressure_diastolic', DonorVitals::DIASTOLIC_MMHG, integer: true, below: 'blood_pressure_systolic')),
                        ])
                        ->columns(2)
                        ->columnSpan(1),
                    TextInput::make('temperature_c')->label('Temperature (°C)')->numeric()->step(0.1)->required(self::onPassed())
                        ->minValue(DonorVitals::TEMPERATURE_C[0])->maxValue(DonorVitals::TEMPERATURE_C[1])
                        ->extraInputAttributes(self::vitalAttributes('temperature_c', DonorVitals::TEMPERATURE_C)),
                    TextInput::make('pulse_rate_bpm')->label('Pulse rate (bpm)')->numeric()->integer()->required(self::onPassed())
                        ->minValue(DonorVitals::PULSE_BPM[0])->maxValue(DonorVitals::PULSE_BPM[1])
                        ->extraInputAttributes(self::vitalAttributes('pulse_rate_bpm', DonorVitals::PULSE_BPM, integer: true)),
                    TextInput::make('weight_kg')->label('Weight (kg)')->numeric()->step(0.01)->required(self::onPassed())
                        ->minValue(DonorVitals::WEIGHT_KG[0])->maxValue(DonorVitals::WEIGHT_KG[1])
                        ->extraInputAttributes(self::vitalAttributes('weight_kg', DonorVitals::WEIGHT_KG)),
                ]),
            ],
            DonationAttemptStatus::WaitingCheckup => [],
            DonationAttemptStatus::WaitingInitialScreening => [
                Grid::make(2)->schema([
                    // B29: asked at every initial screening, starting on the type on the donor's record (the first of the
                    // list when there is none). What is chosen here becomes the donor's record.
                    Select::make('blood_group')
                        ->label('Blood type')
                        ->options(self::BLOOD_GROUPS)
                        ->native(false)
                        ->selectablePlaceholder(false)
                        ->default(self::startingBloodGroup($record, $correcting))
                        // R4.1: the facility this donation is for asked for this type, so it is not chosen here; to record a
                        // different one, staff change the target first. The action takes it from the attempt.
                        ->disabled(fn (): bool => self::lockedBloodGroup($record, $correcting) !== null)
                        ->dehydrated(fn (): bool => self::lockedBloodGroup($record, $correcting) === null)
                        ->helperText(fn (): ?string => self::bloodGroupNote($record, $correcting))
                        ->autofocus()
                        ->required(self::onPassed()),
                    TextInput::make('hemoglobin')->label('Hemoglobin (g/dL)')->numeric()->step(0.1)->required(self::onPassed())
                        // The range depends on the donor's sex, which is on their profile.
                        ->minValue(DonorVitals::hemoglobinLimits(self::donorSex($record))[0])->maxValue(DonorVitals::hemoglobinLimits(self::donorSex($record))[1])
                        ->extraInputAttributes(self::vitalAttributes('hemoglobin', DonorVitals::hemoglobinLimits(self::donorSex($record)), message: DonorVitals::hemoglobinMessage(self::donorSex($record)))),
                ]),
            ],
            DonationAttemptStatus::WaitingPhlebotomy => self::collectionFields($record),
            default => [],
        };
    }

    /**
     * What is filled in before staff type anything: the type screening fixed, and the
     * collection path when only one is possible.
     *
     * @return array<string, mixed>
     */
    public static function defaults(DonationAttempt $record): array
    {
        // The deferral's own starting values too: the form fills only what it is given here.
        $defaults = ['when' => 'now', 'result' => self::passBlockedReason($record) === null ? 'passed' : 'failed', 'severity' => 'TEMPORARY', 'amount' => 3, 'unit' => 'months'];

        // Most often the person recording is the person who did the step. Not the checkup, which is done by someone
        // else, so its name starts empty and is typed.
        if (($column = $record->status->personColumn()) && $column !== 'checked_up_by') {
            $staff = Filament::auth()->user()?->bsfStaffAccount;
            $mine = $staff === null ? null : app(FacilityPersonnelDirectory::class)->choiceFor($staff);

            // Unless they are not on offer (their profile is blocked): then it starts empty.
            $defaults[$column] = $mine !== null && array_key_exists($mine, app(FacilityPersonnelDirectory::class)->options($record->blood_bank_id)) ? $mine : null;
        }

        // The measurements start on their usual values (DonorVitals::STARTING_VALUES).
        if (isset(self::MEASUREMENT_FIELDS[$record->status->value])) {
            $defaults = [...$defaults, ...DonorVitals::startingValues(self::MEASUREMENT_FIELDS[$record->status->value], self::donorSex($record))];
        }

        // The blood type dropdown starts on the donor's recorded type, else its first option (it has no empty one).
        if ($record->status === DonationAttemptStatus::WaitingInitialScreening) {
            $defaults['blood_group'] = self::startingBloodGroup($record, false);
        }

        if ($record->status !== DonationAttemptStatus::WaitingPhlebotomy) {
            return $defaults;
        }

        $options = self::collectionOptions($record);

        return [
            ...$defaults,
            'blood_group' => $record->blood_type === null ? null : $record->blood_type.($record->rh_factor === 'POSITIVE' ? '+' : '-'),
            'anticoagulant' => 'CPDA_1',
            'volume_ml' => BloodComponent::WholeBlood->defaultVolumeMl(),
            'min_temp_c' => BloodComponent::WholeBlood->storageRangeC()[0],
            'max_temp_c' => BloodComponent::WholeBlood->storageRangeC()[1],
            // Another facility asked for how its blood is kept: that is the path, and it is not chosen again.
            'collection_path' => self::lockedCollectionPath($record) ?? ($options?->canQuarantine() === true && ! $options->canProcess()
                ? BloodUnitStatus::Quarantined->value
                : BloodUnitStatus::Processing->value),
        ];
    }

    /** The eight blood types, type and Rh factor together. */
    public const BLOOD_GROUPS = [
        'A+' => 'A+', 'A-' => 'A-', 'B+' => 'B+', 'B-' => 'B-',
        'AB+' => 'AB+', 'AB-' => 'AB-', 'O+' => 'O+', 'O-' => 'O-',
    ];

    /**
     * R4.1 (B29): the blood type ("O+") the initial screening is fixed to: the blood request's own, or the type the
     * facility this donation is for asked for when the donor has none on record. Null when staff choose.
     */
    public static function wantedBloodGroup(DonationAttempt $record): ?string
    {
        return app(DonationTargetService::class)->wantedBloodGroup($record);
    }

    /** The donor's recorded blood type ("O+"), or null when there is none. */
    private static function recordedBloodGroup(DonationAttempt $record): ?string
    {
        return self::donorHasBloodType($record)
            ? $record->donor->blood_type.($record->donor->rh_factor === 'POSITIVE' ? '+' : '-')
            : null;
    }

    /** The type the attempt's initial screening recorded ("O+"), or null before it. */
    private static function screenedBloodGroup(DonationAttempt $record): ?string
    {
        return $record->blood_type === null ? null : $record->blood_type.($record->rh_factor === 'POSITIVE' ? '+' : '-');
    }

    /**
     * B29: what the blood type box starts on. Recording: the facility's wanted type, else the donor's recorded type, else
     * the first of the list. Correcting: the type the screening recorded.
     */
    private static function startingBloodGroup(DonationAttempt $record, bool $correcting): ?string
    {
        if ($correcting) {
            return self::lockedBloodGroup($record, true) ?? self::screenedBloodGroup($record) ?? self::recordedBloodGroup($record);
        }

        return self::wantedBloodGroup($record) ?? self::recordedBloodGroup($record) ?? array_key_first(self::BLOOD_GROUPS);
    }

    /**
     * R4.1: the type the box is fixed to, or null when staff choose. A blood request's own type, and the type another
     * facility asked for: when recording only while the donor has none on record, when correcting whatever the record
     * says. A different result is a change of target.
     */
    private static function lockedBloodGroup(DonationAttempt $record, bool $correcting): ?string
    {
        if (! $correcting || $record->request_id !== null) {
            return self::wantedBloodGroup($record);
        }

        return $record->walkin_blood_type !== null && $record->walkin_rh_factor !== null
            ? $record->walkin_blood_type.($record->walkin_rh_factor === 'POSITIVE' ? '+' : '-')
            : null;
    }

    /** Why the blood type is locked, what the request is for, and what a change does to the record, so staff are not left guessing; null when there is nothing to say. */
    public static function bloodGroupNote(DonationAttempt $record, bool $correcting = false): ?string
    {
        if ($record->request_id !== null && ($fixed = self::lockedBloodGroup($record, $correcting)) !== null) {
            return 'Fixed to the blood request\'s type ('.$fixed.'). Passing confirms the donor is '.$fixed.'. If the result is different, tell the donor and change the target first (Change target).';
        }

        if (self::lockedBloodGroup($record, $correcting) !== null) {
            return 'Set by the request of '.($record->walkinIntendedBsf?->full_name ?? 'the facility this donation is for').'. If the donor\'s result is different, change the target first (Change target).';
        }

        $notes = [];

        if (($recorded = self::recordedBloodGroup($record)) !== null) {
            $notes[] = $correcting
                ? 'A type that differs from the donor\'s record ('.$recorded.') changes the record too.'
                : 'On the donor\'s record: '.$recorded.'. Another type changes the record to it; units of earlier donations keep '.$recorded.'.';
        }

        return $notes === [] ? null : implode(' ', $notes);
    }

    private static function donorSex(DonationAttempt $record): mixed
    {
        return $record->donor?->profile?->sex;
    }

    private static function donorHasBloodType(DonationAttempt $record): bool
    {
        return $record->donor?->blood_type !== null && $record->donor?->rh_factor !== null;
    }

    /**
     * What the browser needs to check a measurement as staff leave its box: the limits, whether
     * it is a whole number, the box it must stay below (diastolic under systolic) and the words
     * to say (the same the server uses). See public/js/app/vitals-validate.js.
     *
     * @param  array{0: int|float, 1: int|float}  $limits
     * @return array<string, string>
     */
    private static function vitalAttributes(string $field, array $limits, bool $integer = false, ?string $below = null, ?string $message = null): array
    {
        return array_filter([
            'data-vital' => '1',
            'data-vital-min' => (string) $limits[0],
            'data-vital-max' => (string) $limits[1],
            'data-vital-integer' => $integer ? '1' : null,
            'data-vital-below' => $below,
            'data-vital-message' => $message ?? DonorVitals::fieldMessages()[$field],
        ], fn (?string $value): bool => $value !== null);
    }

    /**
     * Who did the step: chosen from the facility's own list, or added there in a window (R3.8). The list is given to the browser
     * with the form, which narrows it as staff type; a person who is not there is added with their four name parts, and chosen.
     */
    private static function person(string $name, string $label, DonationAttempt $record): Select
    {
        return PersonnelSelect::make($name, $record->blood_bank_id)
            ->label($label)
            ->required();
    }

    /**
     * @return array<Component>
     */
    private static function collectionFields(DonationAttempt $record): array
    {
        return [
            // The type found at screening, type and Rh factor together. It is shown, not chosen:
            // the unit must match what the screening recorded, so the action takes it from the
            // attempt and the box is locked.
            TextInput::make('blood_group')
                ->label('Blood type')
                ->disabled()
                ->dehydrated(false),

            // R4.2.1: the donor is still present, so this is the moment the request's remaining
            // need is worth stating: per exact component when something is still open, or as
            // the redirect prompt when nothing is.
            Text::make('collection_context')
                ->content(fn (): ?Htmlable => self::collectionContext($record))
                ->columnSpanFull(),

            Grid::make(2)->schema([
                // No "Select an option" row: both start on a value (see defaults()). The cursor starts
                // on the first of them, since the person's name and the blood type are filled.
                Select::make('collection_path')
                    ->label('Collection path')
                    ->options(fn (): array => self::collectionPathOptions($record))
                    ->selectablePlaceholder(false)
                    ->autofocus()
                    // R4.1: locked when the target decides the path: the facility the donation is for said how it wants
                    // the blood kept, or the blood request has slots for only one of the two. The action then takes the
                    // path from the target. To change it, staff change the target.
                    ->disabled(fn (): bool => self::lockedCollectionPath($record) !== null)
                    ->dehydrated(fn (): bool => self::lockedCollectionPath($record) === null)
                    ->helperText(fn (): ?string => self::collectionPathLockNote($record))
                    ->required(self::onPassed()),
                Select::make('anticoagulant')
                    ->label('Anticoagulant')
                    ->options(['CPDA_1' => 'CPDA-1', 'CPD' => 'CPD', 'ACD' => 'ACD'])
                    ->selectablePlaceholder(false)
                    ->required(self::onPassed()),
                // One volume; the action keeps it as both the current and the maximum of the new bag.
                TextInput::make('volume_ml')->label('Volume (mL)')->numeric()->integer()->required(self::onPassed()),
                // Whole blood's storage range; staff may narrow it, never leave it.
                TextInput::make('min_temp_c')->label('Min temp (°C)')->numeric()->integer()->required(self::onPassed())
                    ->minValue(BloodComponent::WholeBlood->storageRangeC()[0])->maxValue(BloodComponent::WholeBlood->storageRangeC()[1])
                    ->extraInputAttributes(StorageTemperatureInputs::attributes('min_temp_c', BloodComponent::WholeBlood)),
                TextInput::make('max_temp_c')->label('Max temp (°C)')->numeric()->integer()->required(self::onPassed())
                    ->minValue(BloodComponent::WholeBlood->storageRangeC()[0])->maxValue(BloodComponent::WholeBlood->storageRangeC()[1])
                    ->extraInputAttributes(StorageTemperatureInputs::attributes('max_temp_c', BloodComponent::WholeBlood)),
            ]),

            // Optional, and kept on the collected unit's own entry. Not the attempt's outcome notes: the Failed
            // side has a box of its own for the deferral's reason, which is required there.
            Textarea::make('collection_notes')
                ->label('Collection notes')
                ->rows(3)
                ->maxLength(2000),
        ];
    }

    /**
     * What is said below the "When did this happen?" fields: at collection, when the unit will expire.
     * The expiry is not typed: it is the collection time plus the anticoagulant's shelf life, so the
     * note follows the chosen anticoagulant in the browser (one line is shown at a time).
     *
     * @return array<Component>
     */
    public static function afterWhenFields(DonationAttempt $record): array
    {
        if ($record->status !== DonationAttemptStatus::WaitingPhlebotomy) {
            return [];
        }

        return collect(['CPDA_1', 'CPD', 'ACD'])->map(fn (string $anticoagulant): Text => Text::make('expiry_note_'.$anticoagulant)
            ->content('This unit will expire '.BloodComponent::WholeBlood->shelfLifeDays($anticoagulant).' days after its collection time.')
            ->visibleJs("\$get('result') !== 'failed' && \$get('anticoagulant') === '{$anticoagulant}'")
            ->columnSpanFull())->all();
    }

    /**
     * R4.2.1: what the linked request still needs, or null for a walk-in, which has no
     * request to satisfy and so no slot-shaped decision.
     */
    public static function collectionOptions(DonationAttempt $record): ?CollectionOptions
    {
        if ($record->request_id === null) {
            return null;
        }

        $request = BloodRequest::query()->find($record->request_id);

        return $request === null
            ? null
            : app(BloodRequestSlotMatcher::class)->collectionOptions($request);
    }

    /**
     * R4.1: the collection path the target decides, or null when staff choose. It is the facility's own answer when
     * the donation is for another facility's stock, and, for a blood request, the one path it still has slots for
     * (whole blood needs an open whole-blood slot, processing an open component slot). A request with slots for both
     * leaves the choice to staff, and one with none leaves nothing to choose: the collection is refused.
     */
    public static function lockedCollectionPath(DonationAttempt $record): ?string
    {
        if ($record->walkin_collection_path !== null) {
            return $record->walkin_collection_path;
        }

        if ($record->request_id === null) {
            return null;
        }

        $paths = array_keys(self::collectionPathOptions($record));

        return count($paths) === 1 ? $paths[0] : null;
    }

    /** The line under a locked Collection path, saying who decided it. */
    private static function collectionPathLockNote(DonationAttempt $record): ?string
    {
        $locked = self::lockedCollectionPath($record);

        if ($locked === null) {
            return null;
        }

        if ($record->walkin_collection_path !== null) {
            return 'Set by the facility this donation is for.';
        }

        return ($locked === BloodUnitStatus::Quarantined->value
            ? 'The blood request only has whole-blood slots open, so the blood is kept as whole blood.'
            : 'The blood request only has component slots open, so the blood is processed to components.')
            .' To change it, change the target.';
    }

    /**
     * R4.2.1: only the paths the request can actually take. Offering an impossible choice and
     * refusing it on submit is the same outcome with a wasted step. The domain still refuses
     * it; this narrows what is offered, not what is enforced.
     *
     * @return array<string, string>
     */
    public static function collectionPathOptions(DonationAttempt $record): array
    {
        $all = [
            BloodUnitStatus::Processing->value => 'Process into components',
            BloodUnitStatus::Quarantined->value => 'Keep as whole blood',
        ];

        if ($record->walkin_collection_path !== null) {
            return array_intersect_key($all, [$record->walkin_collection_path => true]);
        }

        $options = self::collectionOptions($record);

        if ($options === null) {
            return [
                BloodUnitStatus::Processing->value => 'Process into components',
                BloodUnitStatus::Quarantined->value => 'Keep as whole blood',
            ];
        }

        return array_filter([
            BloodUnitStatus::Processing->value => $options->canProcess() ? 'Process into components' : null,
            BloodUnitStatus::Quarantined->value => $options->canQuarantine() ? 'Keep as whole blood' : null,
        ]);
    }

    /**
     * R4.2.1: what the collection decision is being made against. With every slot spoken for,
     * the donation has nowhere to go and staff must redirect it while the donor is still
     * present, so the prompt names both destinations and the control that reaches them.
     */
    public static function collectionContext(DonationAttempt $record): ?Htmlable
    {
        $options = self::collectionOptions($record);

        if ($options === null) {
            return null;
        }

        if (! $options->hasOpenSlots) {
            return new HtmlString(
                'This request has no open slots left, so this donation cannot be completed toward it. '
                    .'Use <strong>Change target</strong> to either make it a walk-in or point it at a different request.'
            );
        }

        $rows = '';

        foreach (BloodComponent::cases() as $component) {
            $open = $options->openSlotsByComponent[$component->value] ?? 0;

            if ($open === 0) {
                continue;
            }

            // One row per component still needed: the component as a badge, then how many more units.
            $rows .= sprintf(
                '<li style="display: flex; align-items: center; gap: 0.5rem;">%s<span style="font-size: 0.875rem;">%d more unit%s needed</span></li>',
                Blade::render('<x-filament::badge color="warning">{{ $label }}</x-filament::badge>', ['label' => $component->getLabel()]),
                $open,
                $open === 1 ? '' : 's',
            );
        }

        // One container for the whole need, so it reads as a single thing the request still asks for.
        return $rows === ''
            ? null
            : new HtmlString(Blade::render(
                '<x-filament::section compact heading="The request still needs" icon="heroicon-o-clipboard-document-list"><ul style="list-style: none; margin: 0; padding: 0; display: grid; gap: 0.375rem;">{!! $rows !!}</ul></x-filament::section>',
                ['rows' => $rows],
            ));
    }
}
