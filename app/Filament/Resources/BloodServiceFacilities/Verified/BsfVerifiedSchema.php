<?php

namespace App\Filament\Resources\BloodServiceFacilities\Verified;

use App\Enums\BsfKind;
use App\Filament\Forms\Components\LocationPicker;
use App\Filament\Forms\Components\ScheduleEditor;
use App\Models\BloodServiceFacility;
use App\Models\BsfUnverified;
use App\Services\Facilities\FacilityNameMatcher;
use App\Support\FacilityNameKey;
use App\Support\PublicFileUrl;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class BsfVerifiedSchema
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            self::detailsSection(kindOnlyOnCreate: true),

            self::operatingHoursSection(),
        ]);
    }

    /**
     * Facility-side profile form (Phase 2, R3.1 facility side).
     *
     * D4: `kind` is read-only on the facility form and stays behind the
     * `BsfVerifiedPolicy` gate. `status` is on neither form: suspend, reactivate
     * and decommission are list actions (each audited), not an editable field. The OCC version anchors
     * are real schema fields here so they round-trip through the Livewire form.
     */
    public static function profile(Schema $schema, array $after = []): Schema
    {
        return $schema->components([
            self::detailsSection(readOnlyKind: true),

            self::operatingHoursSection(),

            ...$after,

            Hidden::make('base_version'),

            Hidden::make('verified_version'),
        ]);
    }

    private static function detailsSection(bool $readOnlyKind = false, bool $kindOnlyOnCreate = false): Section
    {
        return Section::make('Details')
            ->columnSpanFull()
            ->schema([
                // R3.2: an unverified facility that is joining the system is
                // verified here, which freezes it and links it to the new
                // verified facility, so the two are never left unrelated.
                Select::make('promote_from_bsf_id')
                    ->label('Verify an existing unverified facility')
                    ->helperText('Pick it if this facility is already registered as unverified. A new verified facility is created with the name below and the unverified one is frozen; the units and requests that refer to it are not moved. Leave empty to create a new facility.')
                    ->searchable()
                    ->options(fn (): array => self::unverifiedOptions(app(FacilityNameMatcher::class)->listing(60)))
                    ->getSearchResultsUsing(fn (string $search): array => self::unverifiedOptions(app(FacilityNameMatcher::class)->search($search, 30)))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => BloodServiceFacility::query()->find($value)?->display_name)
                    ->live()
                    ->afterStateUpdated(function (mixed $state, mixed $old, Get $get, Set $set): void {
                        if ($state === null) {
                            // Deselected: take back the names it filled in, but
                            // only while they are still the unedited prefill.
                            $previous = $old === null ? null : BloodServiceFacility::query()->find($old);

                            if ($previous !== null) {
                                if ($get('full_name') === $previous->full_name) {
                                    $set('full_name', null);
                                }

                                if ($get('display_name') === $previous->display_name) {
                                    $set('display_name', null);
                                }
                            }

                            return;
                        }

                        $facility = BloodServiceFacility::query()->find($state);

                        if ($facility !== null) {
                            $set('full_name', $facility->full_name);
                            $set('display_name', $facility->display_name);
                        }
                    })
                    ->visible(fn (string $operation): bool => $operation === 'create')
                    ->columnSpanFull(),

                // Shown once the name looked like an existing facility.
                Checkbox::make('confirmed_distinct')
                    ->label('This is a different facility from the ones listed')
                    ->visible(fn ($livewire): bool => (bool) ($livewire->suspectedDuplicate ?? false))
                    ->columnSpanFull(),

                // B65: a facility created or verified has a logo, and once it has one it can be replaced but not
                // removed. One already on file with none is not made to add one when it is edited, and the facility's
                // own profile page is an edit.
                FileUpload::make('logo_img')
                    ->label('Logo')
                    ->image()
                    ->acceptedFileTypes(['image/png', 'image/jpeg'])
                    ->required(fn (string $operation, ?Model $record): bool => $operation === 'create' || filled($record?->logo_img))
                    ->validationMessages(['required' => 'Add the facility\'s logo.'])
                    // A decent logo is well under 1 MB (a 512x512 PNG is ~30-120 KB, a
                    // 1024x1024 PNG with transparency ~100-400 KB, a high-quality JPEG
                    // ~80-250 KB). The uploader rejects a larger file in the browser,
                    // before anything is uploaded, and the server enforces it again.
                    ->maxSize(1024)
                    ->helperText('PNG or JPG, up to 1 MB.')
                    ->disk('public')
                    ->directory('bsf/logos')
                    ->visibility('public')
                    // The saved logo is previewed from the request's own host, so it loads
                    // when the app is not served on APP_URL.
                    ->getUploadedFileUsing(function (FileUpload $component, string $file, string|array|null $storedFileNames): ?array {
                        $info = $component->getUploadedFile($file, $storedFileNames);

                        return $info === null ? null : [...$info, 'url' => PublicFileUrl::forRequest((string) $info['url'])];
                    }),

                Grid::make(2)->schema([
                    TextInput::make('full_name')
                        ->label('Full name')
                        ->required()
                        ->maxLength(255),

                    TextInput::make('display_name')
                        ->required()
                        ->maxLength(255)
                        // R3.2: one name across verified and unverified facilities.
                        ->rule(fn (?Model $record, Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record, $get): void {
                            // Its own row never counts: the record being edited, or
                            // the unverified facility being verified.
                            $own = $record?->getAttribute('bsf_id') ?? $get('promote_from_bsf_id');

                            $taken = BloodServiceFacility::query()
                                ->with('unverified')
                                ->where('name_key', FacilityNameKey::for((string) $value))
                                ->when($own, fn ($query, $id) => $query->whereKeyNot($id))
                                ->first();

                            if ($taken === null) {
                                return;
                            }

                            $fail($taken->unverified !== null
                                ? 'This name belongs to an unverified facility. Select it above to verify it, or enter a different name.'
                                : 'A facility with this name already exists.');
                        }),

                    Radio::make('kind')
                        ->options(BsfKind::class)
                        ->default(BsfKind::BloodStation->value)
                        ->inline()
                        ->required()
                        // No ->live(): the donation hours show or hide in the browser
                        // (visibleJs below), and everything is validated on submit.
                        // A facility's kind is chosen when it is created and changed only by the Change kind action
                        // (ChangeFacilityKindAction, B63), which settles a bank's donation work first.
                        ->disabled(fn (string $operation): bool => $readOnlyKind || $operation !== 'create')
                        // The app admin's Edit page does not show it at all: the kind is changed from the facility's page.
                        // Its value is still in the form's state, which the donation hours read.
                        ->hidden(fn (string $operation): bool => $kindOnlyOnCreate && $operation !== 'create'),
                ]),

                // R3.6: the pin sets latitude/longitude; the barangay is derived from it
                // server-side (BsfVerified), so there is no barangay select.
                LocationPicker::make('latitude')
                    ->label('Location')
                    ->longitudeField('longitude')
                    ->addressField('complete_address')
                    ->required(),

                Hidden::make('longitude')
                    ->required(),

                TextInput::make('complete_address')
                    ->label('Complete address')
                    ->helperText('Prefilled from the map search; edit it freely if the result is wrong or missing.')
                    ->required()
                    ->maxLength(255),
            ]);
    }

    /**
     * Only the facilities that are still unverified: not already verified.
     *
     * @param  Collection<int, array{id: int, name: string, verified: bool, score: float}>  $matches
     * @return array<int, string>
     */
    private static function unverifiedOptions($matches): array
    {
        return $matches
            ->reject(fn (array $match): bool => $match['verified'])
            ->filter(fn (array $match): bool => BsfUnverified::query()->where('bsf_id', $match['id'])->exists())
            ->mapWithKeys(fn (array $match): array => [$match['id'] => $match['name']])
            ->all();
    }

    private static function operatingHoursSection(): Section
    {
        return Section::make('Operating Hours')
            ->columnSpanFull()
            ->key('operating-hours')
            ->headerActions([])
            ->schema([
                // Client-side editors (no server round trip while editing); the whole
                // list is validated when the form is submitted.
                ScheduleEditor::make('work_days_and_hrs')
                    ->label('Work days and hours')
                    ->hiddenLabel()
                    ->initialRows(7)
                    ->twentyFourHoursOnCreate()
                    ->columnSpanFull(),

                // Only blood banks record donations (R4.4/R5.3), so a blood station has
                // no donation hours. Shown or hidden in the browser from the kind radio;
                // on submit only a blood bank's donation hours are kept (the model also
                // clears them if a facility becomes a station).
                ScheduleEditor::make('donation_days_and_hrs')
                    ->label('Donation hours')
                    ->hiddenLabel()
                    ->visibleJs('$get(\'kind\') === \''.BsfKind::BloodBank->value.'\'')
                    ->dehydrated(fn (Get $get): bool => self::isBloodBank($get('kind')))
                    ->columnSpanFull()
                    ->nullable(),
            ]);
    }

    /**
     * The kind field's state reaches a closure as the enum or as its string
     * value depending on where it was set, so accept either.
     */
    private static function isBloodBank(mixed $kind): bool
    {
        return ($kind instanceof BsfKind ? $kind : BsfKind::tryFrom((string) $kind)) === BsfKind::BloodBank;
    }
}
