<?php

namespace App\Filament\Facility\Resources\Patients;

use App\Filament\Facility\Resources\Patients\Pages\ListPatients;
use App\Filament\Facility\Resources\Patients\Pages\ViewPatient;
use App\Filament\Facility\Resources\Patients\RelationManagers\PatientCrossmatchesRelationManager;
use App\Filament\Facility\Resources\Patients\RelationManagers\PatientRequestsRelationManager;
use App\Filament\Forms\PatientFields;
use App\Models\BsfStaffAccount;
use App\Models\Patient;
use App\Services\PatientRoster;
use App\Support\PeopleIcons;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * R5.6 (drafted, B166): the facility's list of patients, kept by its administrators. Staff meet these patients only in the picker of
 * the request form, where a new one is added in a window; this page is where an administrator keeps the list tidy: a misspelling or a
 * wrong birthdate corrected, a duplicate merged, a patient blocked from new requests. The list is the facility's alone (R7.4).
 */
class PatientResource extends Resource
{
    protected static ?string $model = Patient::class;

    protected static ?string $tenantOwnershipRelationshipName = 'facility';

    protected static ?string $slug = 'patients';

    protected static ?string $navigationLabel = 'Patients';

    protected static string|\UnitEnum|null $navigationGroup = 'Other People';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'patient';

    /** A head on a pillow, in a bed: the icon set has none, so it is drawn (see PeopleIcons). */
    public static function getNavigationIcon(): string|\BackedEnum|Htmlable|null
    {
        return PeopleIcons::patient();
    }

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->can('viewAny', self::getModel()) ?? false;
    }

    public static function canCreate(): bool
    {
        return Filament::auth()->user()?->can('create', self::getModel()) ?? false;
    }

    public static function canEdit(Model $record): bool
    {
        return Filament::auth()->user()?->can('update', $record) ?? false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /** Stated explicitly, so another facility's patients can never be listed. */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['createdBy.user.profile'])->withCount('requests');

        $tenant = Filament::getTenant();

        if ($tenant !== null) {
            $query->whereBelongsTo($tenant, 'facility');
        }

        return $query;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Name')->searchable()->sortable(),
                TextColumn::make('sex')->label('Sex')->formatStateUsing(fn (string $state): string => $state === 'FEMALE' ? 'Female' : 'Male'),
                TextColumn::make('birthdate')->label('Birthdate')->date('j M Y')->sortable(),
                TextColumn::make('requests_count')->label('Requests')->numeric()->sortable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (Patient $record): string => $record->standing())
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Active' ? 'success' : 'warning'),
                TextColumn::make('createdBy.user.name')->label('Added by')->placeholder('—'),
                TextColumn::make('created_at')->label('Added')->day()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(['active' => 'Active', 'blocked' => 'Blocked'])
                    ->default('active')
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'blocked' => $query->whereNotNull('blocked_at'),
                        'active' => $query->whereNull('blocked_at'),
                        default => $query,
                    }),
            ])
            ->recordUrl(fn (Patient $record): string => self::getUrl('view', ['record' => $record]))
            ->recordActions([
                ActionGroup::make([
                    self::editAction(),
                    self::mergeAction(),
                    self::blockAction(),
                    self::unblockAction(),
                ]),
            ]);
    }

    /**
     * The patient's page, laid out as a physician's (ManagesPersonnelList): a card with the summary beside tabs. Details says who they
     * are on the list; Requests counts the requests that name them over three periods, and the table of them is under the card.
     */
    public static function infolist(Schema $schema): Schema
    {
        $details = [
            TextEntry::make('name')->label('Name')->icon(Heroicon::OutlinedUser),
            TextEntry::make('last_name')->label('Last name')->icon(Heroicon::OutlinedIdentification),
            TextEntry::make('first_name')->label('First name')->icon(Heroicon::OutlinedIdentification),
            TextEntry::make('middle_name')->label('Middle name')->icon(Heroicon::OutlinedIdentification)->placeholder('—'),
            TextEntry::make('suffix')->label('Suffix')->icon(Heroicon::OutlinedIdentification)->placeholder('—'),
            TextEntry::make('sex')->label('Sex')->icon(Heroicon::OutlinedUser)->formatStateUsing(fn (string $state): string => $state === 'FEMALE' ? 'Female' : 'Male'),
            TextEntry::make('birthdate')->label('Birthdate')->icon(Heroicon::OutlinedCake)->date('j M Y'),
            TextEntry::make('blood_type_label')->label('Blood type')->icon(Heroicon::OutlinedIdentification)->state(fn (Patient $record): ?string => $record->bloodType())->placeholder('Not given yet'),
            TextEntry::make('createdBy.user.name')->label('Added by')->icon(Heroicon::OutlinedUserPlus)->placeholder('—'),
            TextEntry::make('created_at')->label('Added')->icon(Heroicon::OutlinedCalendarDays)->dateTime(),
        ];

        foreach ($details as $entry) {
            $entry->iconColor('gray')->weight(FontWeight::SemiBold);
        }

        return $schema->components([
            View::make('filament.facility.personnel-card')
                ->columnSpanFull()
                ->childComponents([
                    TextEntry::make('summary_blood_type')
                        ->label('Blood type')
                        ->weight(FontWeight::SemiBold)
                        ->state(fn (Patient $record): string => $record->bloodType() ?? '—'),
                    TextEntry::make('summary_sex')
                        ->label('Sex')
                        ->weight(FontWeight::SemiBold)
                        ->state(fn (Patient $record): string => $record->sex === 'FEMALE' ? 'Female' : 'Male'),
                    TextEntry::make('summary_birthdate')
                        ->label('Birthdate')
                        ->weight(FontWeight::SemiBold)
                        ->state(fn (Patient $record): string => $record->birthdate->format('M j, Y')),
                    TextEntry::make('summary_added')
                        ->label('Added')
                        ->weight(FontWeight::SemiBold)
                        ->state(fn (Patient $record): ?string => $record->created_at?->format('M j, Y')),
                    TextEntry::make('summary_requests')
                        ->label('Requests, last 30 days')
                        ->weight(FontWeight::SemiBold)
                        ->state(fn (Patient $record): int => $record->requestCount(now()->subDays(30))),
                ], 'summary')
                ->schema([
                    Tabs::make('Patient information')
                        ->key('patientTabs', isInheritable: false)
                        ->contained(false)
                        ->persistTab(true)
                        ->extraAttributes(['class' => '[&>.fi-tabs]:mx-0! [&>.fi-tabs]:w-fit [&>.fi-tabs]:border-0 [&>.fi-tabs]:ring-0! [&>.fi-tabs]:shadow-none [&>.fi-tabs]:bg-transparent! [&>.fi-tabs]:p-0! [&>.fi-sc-tabs-tab]:border-t [&>.fi-sc-tabs-tab]:border-gray-200 [&>.fi-sc-tabs-tab]:pt-5 dark:[&>.fi-sc-tabs-tab]:border-white/10'])
                        ->tabs([
                            Tab::make('Details')
                                ->icon(Heroicon::OutlinedIdentification)
                                ->schema([
                                    Section::make('Details')
                                        ->description('Who they are on the facility\'s list of patients.')
                                        ->contained(false)
                                        ->columns(['default' => 1, 'sm' => 2])
                                        ->schema($details),
                                ]),
                            Tab::make('Requests')
                                ->icon(Heroicon::OutlinedClipboardDocumentList)
                                ->schema([
                                    Section::make('Requests that name them')
                                        ->description('The facility\'s own requests for this patient. The table below lists them.')
                                        ->contained(false)
                                        ->columns(['default' => 1, 'sm' => 3])
                                        ->schema([
                                            TextEntry::make('requests_7')->label('Last 7 days')->weight(FontWeight::SemiBold)
                                                ->state(fn (Patient $record): int => $record->requestCount(now()->subDays(7))),
                                            TextEntry::make('requests_30')->label('Last 30 days')->weight(FontWeight::SemiBold)
                                                ->state(fn (Patient $record): int => $record->requestCount(now()->subDays(30))),
                                            TextEntry::make('requests_all')->label('All time')->weight(FontWeight::SemiBold)
                                                ->state(fn (Patient $record): int => $record->requestCount()),
                                        ]),
                                ]),
                        ]),
                ]),
        ]);
    }

    public static function getRelations(): array
    {
        return [PatientRequestsRelationManager::class, PatientCrossmatchesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPatients::route('/'),
            'view' => ViewPatient::route('/{record}'),
        ];
    }

    private static function actor(): BsfStaffAccount
    {
        return Filament::auth()->user()->bsfStaffAccount;
    }

    /** Correct the name, the sex or the birthdate, for the list and for every request that names the patient. */
    public static function editAction(): Action
    {
        return Action::make('edit')
            ->label('Edit')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (Patient $record): bool => ! $record->isBlocked())
            ->fillForm(fn (Patient $record): array => [
                'last_name' => $record->last_name,
                'first_name' => $record->first_name,
                'middle_name' => $record->middle_name,
                'suffix' => $record->suffix,
                'sex' => $record->sex,
                'birthdate' => $record->birthdate->toDateString(),
                'version' => $record->version,
            ])
            ->schema([
                Hidden::make('version'),
                ...PatientFields::make(),
            ])
            ->modalDescription('Requests that name this patient show the corrected name.')
            ->action(fn (Patient $record, array $data, Action $action) => self::changing($action, function () use ($record, $data): void {
                app(PatientRoster::class)->update($record, $data, self::actor(), (int) $data['version']);

                Notification::make()->title('Saved')->success()->send();
            }));
    }

    /** Fold a duplicate into the patient it is. Two entries that differ in sex or birthdate ask for a confirmation. */
    public static function mergeAction(): Action
    {
        return Action::make('merge')
            ->label('Merge into…')
            ->icon(Heroicon::OutlinedArrowsPointingIn)
            ->visible(fn (Patient $record): bool => ! $record->isBlocked())
            ->modalDescription('Use this when the same patient was entered twice. Every request naming this entry will name the patient you choose, and this entry is deleted.')
            ->fillForm(fn (Patient $record): array => ['version' => $record->version])
            ->schema(fn (Patient $record): array => [
                Hidden::make('version'),
                Select::make('into')
                    ->label('This patient is really…')
                    ->options(fn (): array => Patient::query()
                        ->forFacility($record->bsf_verified_id)
                        ->active()
                        ->whereKeyNot($record->getKey())
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(fn (Patient $patient): array => [(string) $patient->getKey() => $patient->label()])
                        ->all())
                    ->searchable()
                    ->required(),
                // Shown in the browser as soon as the chosen entry differs in sex or birthdate (no request); the server asks again.
                Checkbox::make('confirm_differences')
                    ->label('They are the same person although the sex or birthdate differs.')
                    ->visibleJs('('.json_encode(self::differing($record)).').includes(String($get(\'into\')))'),
            ])
            ->requiresConfirmation()
            ->action(fn (Patient $record, array $data, Action $action) => self::changing($action, function () use ($record, $data): void {
                $into = Patient::query()->findOrFail($data['into']);

                app(PatientRoster::class)->merge($record, $into, self::actor(), (int) $data['version'], (bool) ($data['confirm_differences'] ?? false));

                Notification::make()->title('Merged')->success()->send();
            }));
    }

    /**
     * The ids (as text) of the facility's other patients whose sex or birthdate is not this patient's, for the merge window's check.
     *
     * @return list<string>
     */
    private static function differing(Patient $record): array
    {
        return Patient::query()
            ->forFacility($record->bsf_verified_id)
            ->whereKeyNot($record->getKey())
            ->where(fn (Builder $query): Builder => $query->where('sex', '!=', $record->sex)->orWhereDate('birthdate', '!=', $record->birthdate->toDateString()))
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();
    }

    public static function blockAction(): Action
    {
        return Action::make('block')
            ->label('Block')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->visible(fn (Patient $record): bool => ! $record->isBlocked())
            ->requiresConfirmation()
            ->modalDescription('They will no longer be offered and cannot be chosen for a new request. Requests that already name them are kept.')
            ->fillForm(fn (Patient $record): array => ['version' => $record->version])
            ->schema([Hidden::make('version')])
            ->action(fn (Patient $record, array $data, Action $action) => self::changing($action, function () use ($record, $data): void {
                app(PatientRoster::class)->block($record, self::actor(), (int) $data['version']);

                Notification::make()->title('Blocked')->success()->send();
            }));
    }

    public static function unblockAction(): Action
    {
        return Action::make('unblock')
            ->label('Unblock')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->visible(fn (Patient $record): bool => $record->isBlocked())
            ->requiresConfirmation()
            ->fillForm(fn (Patient $record): array => ['version' => $record->version])
            ->schema([Hidden::make('version')])
            ->action(fn (Patient $record, array $data, Action $action) => self::changing($action, function () use ($record, $data): void {
                app(PatientRoster::class)->unblock($record, self::actor(), (int) $data['version']);

                Notification::make()->title('Unblocked')->success()->send();
            }));
    }

    /**
     * Runs a change; if the entry was changed by someone else since the window opened, the window closes with a notice instead of
     * overwriting their change. Other refusals (a patient already on the list, say) are left to show on the field.
     */
    private static function changing(Action $action, Closure $change): void
    {
        try {
            $change();
        } catch (ValidationException $e) {
            if (! array_key_exists('version', $e->errors())) {
                throw $e;
            }

            Notification::make()
                ->title('Changed by someone else')
                ->body($e->errors()['version'][0])
                ->danger()
                ->send();

            $action->cancel();
        }
    }
}
