<?php

namespace App\Filament\Facility\Resources\BloodUnits;

use App\Actions\AddUnitFromOutsideAction;
use App\Enums\AdditiveSolution;
use App\Enums\BloodComponent;
use App\Filament\Forms\Components\FacilityPicker;
use App\Support\StorageTemperatureInputs;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;

/**
 * R4.2.9's add-from-outside form.
 *
 * Two deliberate shapes here. `collection` is staff-entered with no default,
 * because the real collection date almost always predates when someone gets
 * around to typing the unit in - the column's own CURRENT_TIMESTAMP default is
 * left untouched, and this is the application-level prompt the requirement asks
 * for. And the attestation is a fixed, non-editable statement plus a single
 * confirmation: there is no control anywhere on this form that could express a
 * reactive, partial, or unconfirmed result.
 */
class BloodUnitSchema
{
    /** Blood type as staff say it, mapped to the two stored columns. */
    public const BLOOD_TYPES = [
        'A+' => 'A+',
        'A-' => 'A-',
        'B+' => 'B+',
        'B-' => 'B-',
        'AB+' => 'AB+',
        'AB-' => 'AB-',
        'O+' => 'O+',
        'O-' => 'O-',
    ];

    /**
     * @param  array<string, mixed>  $data  form state
     * @return array<string, mixed> the same, with `blood_type` split into `type` and `rh_factor`
     */
    public static function splitBloodType(array $data): array
    {
        $bloodType = (string) ($data['blood_type'] ?? '');
        unset($data['blood_type']);

        if ($bloodType !== '') {
            $data['type'] = rtrim($bloodType, '+-');
            $data['rh_factor'] = str_ends_with($bloodType, '+') ? 'POSITIVE' : 'NEGATIVE';
        }

        return $data;
    }

    /** The usual volume of each component, for the browser to start the volume boxes from. */
    private static function usualVolumes(): array
    {
        return collect(BloodComponent::cases())
            ->mapWithKeys(fn (BloodComponent $component): array => [$component->value => $component->defaultVolumeMl()])
            ->all();
    }

    /** The storage range of each component, for the browser to start the temperature boxes from. */
    private static function storageRanges(): array
    {
        return collect(BloodComponent::cases())
            ->mapWithKeys(fn (BloodComponent $component): array => [$component->value => $component->storageRangeC()])
            ->all();
    }

    /**
     * The browser script that sets the expiration to the collection time plus the shelf life of the
     * chosen component, anticoagulant and (for packed RBC) additive solution. Run when any of them
     * changes; it does nothing until the collection time is filled in, and for packed RBC until an
     * additive solution is chosen.
     */
    private static function expiryJs(): string
    {
        $life = collect(BloodComponent::cases())->mapWithKeys(fn (BloodComponent $component): array => [
            $component->value => collect(['CPDA_1', 'CPD', 'ACD'])
                ->mapWithKeys(fn (string $anticoagulant): array => [$anticoagulant => $component->shelfLifeDays($anticoagulant)])
                ->all(),
        ])->all();

        $additiveDays = collect(AdditiveSolution::cases())
            ->filter(fn (AdditiveSolution $additive): bool => $additive->shelfLifeDays() !== null)
            ->mapWithKeys(fn (AdditiveSolution $additive): array => [$additive->value => $additive->shelfLifeDays()])
            ->all();

        return 'const life = '.Js::from($life).'; const additiveDays = '.Js::from($additiveDays).';'.<<<'JS'

            let days = (life[$get('component')] || {})[$get('anticoagulant')];
            if ($get('component') === 'PACKED_RBC') {
                days = $get('additive_solution') ? (additiveDays[$get('additive_solution')] ?? days) : undefined;
            }
            const at = $get('collection');
            if (days !== undefined && at) {
                const date = new Date(String(at).replace(' ', 'T'));
                if (! isNaN(date)) {
                    date.setDate(date.getDate() + days);
                    const two = (n) => String(n).padStart(2, '0');
                    $set('expiration', date.getFullYear() + '-' + two(date.getMonth() + 1) + '-' + two(date.getDate())
                        + ' ' + two(date.getHours()) + ':' + two(date.getMinutes()) + ':' + two(date.getSeconds()));
                }
            }
            JS;
    }

    /**
     * @return array<Component>
     */
    public static function createForm(): array
    {
        return [
            self::identifySection(),

            Section::make('Unit details')
                ->description('Enter the unit exactly as the source facility recorded it. No donation was collected inside this system, so there is no donor to link.')
                ->columns(2)
                ->visible(self::onSteps('new', 'reentry'))
                ->schema([
                    // What the lookup step recorded, so it is plain what the
                    // unit will carry. Changing it means going back.
                    Placeholder::make('identification')
                        ->label('Outside number')
                        ->content(fn ($livewire): HtmlString => self::identification($livewire))
                        ->columnSpanFull(),

                    // R3.2: a unit's source is very often a facility outside the system,
                    // so the picker lists unverified facilities too, finds near
                    // spellings, and adds a new one in place.
                    FacilityPicker::make('source_bsf_id')
                        ->disabled(self::locked())
                        ->label('Source facility')
                        ->helperText('Where this unit came from. Not necessarily this facility. If it is not listed, add it.')
                        ->required(),

                    // One control for the ABO group and Rh together. It is only
                    // the form's shape: `blood_type` is split back into the two
                    // stored columns, type and rh_factor, before the add.
                    Select::make('blood_type')
                        ->disabled(self::locked())
                        ->label('Blood type')
                        ->options(self::BLOOD_TYPES)
                        // The closed box shows its first option, so the value has to start there too: without
                        // it the box looks filled and is refused as empty on submit.
                        ->default(array_key_first(self::BLOOD_TYPES))
                        ->selectablePlaceholder(false)
                        ->required(),

                    Select::make('component')
                        ->disabled(self::locked())
                        ->label('Component')
                        ->options(BloodComponent::options())
                        ->default(BloodComponent::WholeBlood->value)
                        // In the browser, not a request: a different component means a different usual
                        // bag size, and both volumes start again from it. Staff can still change them.
                        ->afterStateUpdatedJs(
                            'const usual = '.Js::from(self::usualVolumes()).'; const range = '.Js::from(self::storageRanges()).';'.<<<'JS'

                            $set('additive_solution', $state === 'PACKED_RBC' ? 'NONE' : null);
                            if (usual[$state] !== undefined) {
                                $set('max_approx_volume_ml', usual[$state]);
                                $set('current_approx_volume_ml', usual[$state]);
                                $set('min_temp_c', range[$state][0]);
                                $set('max_temp_c', range[$state][1]);
                            }
                            JS.self::expiryJs()
                        )
                        ->selectablePlaceholder(false)
                        ->required(),

                    Select::make('anticoagulant')
                        ->disabled(self::locked())
                        ->label('Anticoagulant')
                        ->options(['CPDA_1' => 'CPDA-1', 'CPD' => 'CPD', 'ACD' => 'ACD'])
                        ->default('CPDA_1')
                        // In the browser: whole blood and packed RBC expire by the anticoagulant, the
                        // others do not (see expiryJs()). The expiration can still be changed by hand.
                        ->afterStateUpdatedJs(self::expiryJs())
                        ->selectablePlaceholder(false)
                        ->required(),

                    // Packed RBC only: the solution the red cells are kept in decides how long they last. It
                    // starts on None (set when the component becomes packed RBC), so the expiry is always worked out.
                    Select::make('additive_solution')
                        ->disabled(self::locked())
                        ->label('Additive solution')
                        ->options(AdditiveSolution::options())
                        ->selectablePlaceholder(false)
                        ->visibleJs("\$get('component') === 'PACKED_RBC'")
                        ->afterStateUpdatedJs(self::expiryJs()),
                ]),

            Section::make('Volume and storage')
                ->columns(2)
                ->visible(self::onSteps('new', 'reentry'))
                ->schema([
                    TextInput::make('max_approx_volume_ml')
                        ->disabled(self::locked())
                        ->label('Max volume (mL)')
                        ->numeric()
                        ->integer()
                        ->default(BloodComponent::WholeBlood->defaultVolumeMl())
                        // The current volume follows the maximum until staff set it to something else
                        // (in the browser, not a request).
                        ->afterStateUpdatedJs(<<<'JS'
                            const current = $get('current_approx_volume_ml');
                            if (current === null || current === '' || String(current) === String($old)) {
                                $set('current_approx_volume_ml', $state);
                            }
                            JS)
                        ->required(),

                    // The one field that stays open on a return: the volume
                    // can have gone down while the unit was away, never up.
                    TextInput::make('current_approx_volume_ml')
                        ->label('Current volume (mL)')
                        ->numeric()
                        ->integer()
                        ->default(BloodComponent::WholeBlood->defaultVolumeMl())
                        ->minValue(0)
                        ->maxValue(fn ($livewire): ?int => $livewire->step === 'reentry' ? $livewire->reentryMaxVolume() : null)
                        ->helperText(fn ($livewire): ?string => $livewire->step === 'reentry'
                            ? "It can only be lowered: at most {$livewire->reentryMaxVolume()} mL, what it was when it left."
                            : null)
                        ->required(),

                    TextInput::make('min_temp_c')
                        ->disabled(self::locked())
                        ->label('Min temp (°C)')
                        ->numeric()
                        ->integer()
                        ->default(BloodComponent::WholeBlood->storageRangeC()[0])
                        ->extraInputAttributes(StorageTemperatureInputs::attributes('min_temp_c', advisory: true))
                        ->required(),

                    TextInput::make('max_temp_c')
                        ->disabled(self::locked())
                        ->label('Max temp (°C)')
                        ->numeric()
                        ->integer()
                        ->default(BloodComponent::WholeBlood->storageRangeC()[1])
                        ->extraInputAttributes(StorageTemperatureInputs::attributes('max_temp_c', advisory: true))
                        ->required(),
                ]),

            Section::make('Dates')
                ->columns(2)
                ->visible(self::onSteps('new', 'reentry'))
                ->schema([
                    // No default on purpose - see the class docblock.
                    DateTimePicker::make('collection')
                        ->disabled(self::locked())
                        ->label('Collection date and time')
                        ->helperText('Almost always earlier than today. This is the real collection time, not the moment of entry.')
                        ->afterStateUpdatedJs(self::expiryJs())
                        ->required(),

                    DateTimePicker::make('expiration')
                        ->disabled(self::locked())
                        ->label('Expiration')
                        ->helperText('Starts as the collection time plus the shelf life of the component, its anticoagulant and (for packed RBC) its additive solution, and follows them when they change; it can still be set to what the bag says. A unit added already past this date is recorded for discard rather than stored.')
                        ->required(),
                ]),

            // The statement is the checkbox's own label: ticking it is the
            // attestation, made by the signed-in staff member, whose name is
            // recorded as `final_screened_by` (R4.2.9 / R4.2.4). There is no
            // control on this form that could express a reactive, partial or
            // unconfirmed result.
            Section::make('Notes')
                ->visible(self::onSteps('new', 'reentry'))
                ->schema([
                    Textarea::make('notes')
                        ->label('Notes')
                        ->helperText('Optional: anything worth keeping with the unit, such as the condition it arrived in. Kept on its history.')
                        ->rows(2)
                        ->maxLength(2000),
                ]),

            // A returning unit asks for it only when it left before its screening was recorded.
            Section::make('Screening result')
                ->visible(fn ($livewire): bool => $livewire->step === 'new'
                    || ($livewire->step === 'reentry' && $livewire->reentryNeedsAttestation()))
                ->schema([
                    Checkbox::make('non_reactive_confirmed')
                        ->label(fn (): HtmlString => self::attestationStatement())
                        ->accepted()
                        ->required(),
                ]),
        ];
    }

    /**
     * The fixed attestation, with the infectious-disease markers in bold so
     * they stand out from the sentence around them. The text itself is the
     * action's constant; only its presentation is added here.
     */
    private static function attestationStatement(): HtmlString
    {
        $html = e(AddUnitFromOutsideAction::ATTESTATION);

        foreach (['HIV 1&amp;2 Ag/Ab', 'HBsAg', 'HCV Ag/Ab', 'MALARIA Ag and Ab', 'SYPHILIS Ab'] as $marker) {
            $html = str_replace($marker, '<strong>'.$marker.'</strong>', $html);
        }

        return new HtmlString($html);
    }

    /**
     * The outside number the unit carries, set apart so it reads as an
     * identifier: each part in a badge, in a fixed-width face so that
     * characters that look alike (0 and O, 1 and l) can be told apart against
     * the label in hand.
     */
    private static function identification($livewire): HtmlString
    {
        // A unit coming back already has the serial number this system
        // issued it, which is what staff check the bag against, so it comes
        // first. A new unit has none yet.
        $system = $livewire->step === 'reentry' && filled($livewire->reentrySerial)
            ? ['System serial number' => $livewire->reentrySerial]
            : [];

        $outside = match (true) {
            filled($livewire->outsideSerial) => [
                ($system === [] ? 'Serial number' : 'Outside serial number') => $livewire->outsideSerial,
            ],
            filled($livewire->din) => array_filter([
                'DIN' => $livewire->din,
                'Product code' => $livewire->productCode,
            ], filled(...)),
            default => [],
        };

        $parts = [...$system, ...$outside];

        $html = collect($parts)->map(fn (string $value, string $name): string => Blade::render(
            '<span style="display:inline-flex;align-items:center;gap:.5rem">
                <span style="font-size:.8125rem;opacity:.7">{{ $name }}</span>
                <x-filament::badge color="primary" size="lg">
                    <span style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;letter-spacing:.02em">{{ $value }}</span>
                </x-filament::badge>
            </span>',
            ['name' => $name, 'value' => $value],
        ))->implode('');

        return new HtmlString('<div style="display:flex;flex-wrap:wrap;align-items:center;gap:.75rem 1.5rem">'.$html.'</div>');
    }

    /** @return \Closure(mixed): bool */
    private static function onStep(string $step): \Closure
    {
        return fn ($livewire): bool => $livewire->step === $step;
    }

    /** @return \Closure(mixed): bool */
    private static function onSteps(string ...$steps): \Closure
    {
        return fn ($livewire): bool => in_array($livewire->step, $steps, true);
    }

    /** A unit being returned is already on record; only its volume may change. */
    private static function locked(): \Closure
    {
        return fn ($livewire): bool => $livewire->step === 'reentry';
    }

    /**
     * Step 1: how is this unit identified? The radio only decides which
     * fields show, and runs in the browser. A serial number is a single value
     * (the system's own, or a plain one the unit arrived with); a DIN is
     * always entered with its product code, because components of one
     * donation share the DIN and only the pair tells them apart.
     */
    private static function identifySection(): Section
    {
        return Section::make('Identify the unit')
            ->description('Start with the number the unit already carries. If this system has seen it before, it is filled in and only its volume can change.')
            ->visible(self::onStep('identify'))
            ->schema([
                Radio::make('identified_by')
                    ->label('The unit has')
                    ->options([
                        'serial' => 'A serial number',
                        'label' => 'A DIN and product code',
                    ])
                    ->default('serial')
                    ->inline()
                    ->required(),

                TextInput::make('serial_lookup')
                    ->label('Serial number')
                    ->helperText('Either the serial number this system printed on the unit, or one the unit arrived with.')
                    ->visibleJs(<<<'JS'
                        $get('identified_by') === 'serial'
                        JS)
                    ->requiredIf('identified_by', 'serial')
                    // Enter looks the number up, as long as something is typed.
                    ->extraInputAttributes(['x-on:keydown.enter.prevent' => "if (\$el.value.trim() !== '') { \$set('serial_lookup', \$el.value); \$wire.lookUp() }"])
                    ->maxLength(64),

                TextInput::make('external_din')
                    ->label('DIN')
                    ->helperText('The donation number from the unit\'s label. Components of one donation share it.')
                    ->visibleJs(<<<'JS'
                        $get('identified_by') === 'label'
                        JS)
                    ->requiredIf('identified_by', 'label')
                    // Enter goes on to the product code while it is empty, and looks the pair up once both are typed.
                    ->extraInputAttributes([
                        'data-code-pair' => 'din',
                        'x-on:keydown.enter.prevent' => "\$set('external_din', \$el.value); if (\$el.value.trim() !== '') { if ((\$get('external_product_code') ?? '').trim() === '') { \$el.closest('form')?.querySelector('[data-code-pair=product]')?.focus() } else { \$wire.lookUp() } }",
                    ])
                    ->maxLength(64),

                TextInput::make('external_product_code')
                    ->label('Product code')
                    ->helperText('From the same label. It tells components of one donation apart.')
                    ->visibleJs(<<<'JS'
                        $get('identified_by') === 'label'
                        JS)
                    ->requiredIf('identified_by', 'label')
                    // Enter goes back to the DIN while it is empty, and looks the pair up once both are typed.
                    ->extraInputAttributes([
                        'data-code-pair' => 'product',
                        'x-on:keydown.enter.prevent' => "\$set('external_product_code', \$el.value); if (\$el.value.trim() !== '') { if ((\$get('external_din') ?? '').trim() === '') { \$el.closest('form')?.querySelector('[data-code-pair=din]')?.focus() } else { \$wire.lookUp() } }",
                    ])
                    ->maxLength(32),
            ]);
    }
}
