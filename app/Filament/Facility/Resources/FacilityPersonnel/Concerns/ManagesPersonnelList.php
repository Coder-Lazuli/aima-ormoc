<?php

namespace App\Filament\Facility\Resources\FacilityPersonnel\Concerns;

use App\Enums\PersonnelKind;
use App\Enums\ProfileBlockStatus;
use App\Filament\Forms\PersonNameFields;
use App\Models\BsfStaffAccount;
use App\Models\FacilityPersonnel;
use App\Services\FacilityPersonnelRoster;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * R3.8, R5.1 (drafted, B166): what the two lists of a facility's people, Physicians and Other Personnel, have in common: one table,
 * one page for a person, and the changes an administrator makes (edit, block, unblock, merge, tie to an account). Each resource says
 * which list it is (`kind()`), and its query holds only that list's people of the tenant facility.
 *
 * Staff meet these people only in the pickers of the forms, where a new one is added in a window; these pages are where an
 * administrator keeps the lists tidy: a misspelling corrected, a person moved to the other list, a duplicate merged, a person who
 * has left (or asked not to be used) blocked.
 */
trait ManagesPersonnelList
{
    /** Which list this resource is. */
    abstract public static function kind(): PersonnelKind;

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

    /** Stated explicitly, so another facility's people, and the other list's, can never be listed. */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['createdBy.user.profile', 'account.user.profile'])->ofKind(static::kind());

        $tenant = Filament::getTenant();

        if ($tenant !== null) {
            $query->whereBelongsTo($tenant, 'facility');
        }

        return $query;
    }

    /** The periods the Records count can look back over. */
    private const PERIODS = ['7' => 'Last 7 days', '30' => 'Last 30 days', 'all' => 'All time'];

    private const DEFAULT_PERIOD = '30';

    /** The chosen period as it is kept; an unknown or missing choice is the default. */
    private static function periodKey(mixed $value): string
    {
        return array_key_exists((string) $value, self::PERIODS) ? (string) $value : self::DEFAULT_PERIOD;
    }

    /** How many days back the count looks, or null for all time. */
    private static function periodDays(mixed $value): ?int
    {
        $key = self::periodKey($value);

        return $key === 'all' ? null : (int) $key;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Name')->searchable()->sortable(),
                TextColumn::make('account')
                    ->label('Account')
                    ->state(fn (FacilityPersonnel $record): string => $record->bsf_staff_account_id !== null ? 'Has an account' : 'No account')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Has an account' ? 'success' : 'gray'),
                TextColumn::make('records_count')
                    ->label(fn (HasTable $livewire): string => 'Records ('.strtolower(self::PERIODS[self::periodKey($livewire->getTableFilterState('period')['value'] ?? null)]).')')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (FacilityPersonnel $record): string => $record->standing())
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Active' ? 'success' : 'warning'),
                TextColumn::make('createdBy.user.name')->label('Added by')->placeholder('—'),
                TextColumn::make('created_at')->label('Added')->day()->sortable(),
            ])
            ->filters([
                // The people this page is for: those with no account. Account holders are listed here
                // only because records name them; the account is where they are managed.
                SelectFilter::make('account')
                    ->label('Account')
                    ->options(['none' => 'No account', 'has' => 'Has an account'])
                    ->default('none')
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'none' => $query->whereNull('bsf_staff_account_id'),
                        'has' => $query->whereNotNull('bsf_staff_account_id'),
                        default => $query,
                    }),
                // How far back the Records count looks, so a long-time worker's total is not shown ever larger. It changes
                // the number only: everyone stays listed.
                SelectFilter::make('period')
                    ->label('Records in')
                    ->options(self::PERIODS)
                    ->default(self::DEFAULT_PERIOD)
                    ->selectablePlaceholder(false)
                    // The choice narrows no rows (no `where period = …`).
                    ->query(fn (Builder $query): Builder => $query)
                    // The base query, not the filter's own: the count is a column of the list, and a filter's own query is a nested group.
                    ->baseQuery(function (Builder $query, array $data): void {
                        $query->withRecordCount(($days = self::periodDays($data['value'] ?? null)) === null ? null : now()->subDays($days));
                    }),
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
            // A row opens the person's page: their details, and the log of what they did (R3.8, R7.5).
            ->recordUrl(fn (FacilityPersonnel $record): string => static::getUrl('view', ['record' => $record]))
            ->recordActions([
                ActionGroup::make([
                    static::editAction(),
                    static::linkAction(),
                    static::mergeAction(),
                    static::blockAction(),
                    static::unblockAction(),
                ]),
            ]);
    }

    /**
     * The person's page, laid out like an account's (AccountInfolist): a card with the summary beside tabs. Details says
     * who they are on the list; Records says how many records name them over three periods. What they did is the domain
     * log, opened from the page's button (R3.8, R7.5): the logs hold no names, so a person is found through the records
     * that name them.
     */
    public static function infolist(Schema $schema): Schema
    {
        $details = [
            TextEntry::make('name')->label('Name')->icon(Heroicon::OutlinedUser),
            TextEntry::make('last_name')->label('Last name')->icon(Heroicon::OutlinedIdentification),
            TextEntry::make('first_name')->label('First name')->icon(Heroicon::OutlinedIdentification)->placeholder('—'),
            TextEntry::make('middle_name')->label('Middle name')->icon(Heroicon::OutlinedIdentification)->placeholder('—'),
            TextEntry::make('suffix')->label('Suffix')->icon(Heroicon::OutlinedIdentification)->placeholder('—'),
            TextEntry::make('account')
                ->label('Account')
                ->icon(Heroicon::OutlinedKey)
                ->state(fn (FacilityPersonnel $record): string => $record->bsf_staff_account_id !== null ? 'Has an account' : 'No account')
                ->badge()
                ->color(fn (string $state): string => $state === 'Has an account' ? 'success' : 'gray'),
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
                    TextEntry::make('summary_account')
                        ->label('Account')
                        ->weight(FontWeight::SemiBold)
                        ->state(fn (FacilityPersonnel $record): string => $record->bsf_staff_account_id !== null ? 'Has an account' : 'No account'),
                    TextEntry::make('summary_added')
                        ->label('Added')
                        ->weight(FontWeight::SemiBold)
                        ->state(fn (FacilityPersonnel $record): ?string => $record->created_at?->format('M j, Y')),
                    TextEntry::make('summary_records')
                        ->label('Records, last 30 days')
                        ->weight(FontWeight::SemiBold)
                        ->state(fn (FacilityPersonnel $record): int => $record->recordCount(now()->subDays(30))),
                ], 'summary')
                ->schema([
                    Tabs::make('Person information')
                        ->key('personnelTabs', isInheritable: false)
                        ->contained(false)
                        ->persistTab(true)
                        ->extraAttributes(['class' => '[&>.fi-tabs]:mx-0! [&>.fi-tabs]:w-fit [&>.fi-tabs]:border-0 [&>.fi-tabs]:ring-0! [&>.fi-tabs]:shadow-none [&>.fi-tabs]:bg-transparent! [&>.fi-tabs]:p-0! [&>.fi-sc-tabs-tab]:border-t [&>.fi-sc-tabs-tab]:border-gray-200 [&>.fi-sc-tabs-tab]:pt-5 dark:[&>.fi-sc-tabs-tab]:border-white/10'])
                        ->tabs([
                            Tab::make('Details')
                                ->icon(Heroicon::OutlinedIdentification)
                                ->schema([
                                    Section::make('Details')
                                        ->description('Who they are on the list.')
                                        ->contained(false)
                                        ->columns(['default' => 1, 'sm' => 2])
                                        ->schema($details),
                                ]),
                            Tab::make('Records')
                                ->icon(Heroicon::OutlinedClipboardDocumentList)
                                ->schema([
                                    Section::make('Records that name them')
                                        ->description('Steps of donations and blood requests they are the physician of. Open the domain log to see them.')
                                        ->contained(false)
                                        ->columns(['default' => 1, 'sm' => 3])
                                        ->schema([
                                            TextEntry::make('records_7')->label('Last 7 days')->weight(FontWeight::SemiBold)
                                                ->state(fn (FacilityPersonnel $record): int => $record->recordCount(now()->subDays(7))),
                                            TextEntry::make('records_30')->label('Last 30 days')->weight(FontWeight::SemiBold)
                                                ->state(fn (FacilityPersonnel $record): int => $record->recordCount(now()->subDays(30))),
                                            TextEntry::make('records_all')->label('All time')->weight(FontWeight::SemiBold)
                                                ->state(fn (FacilityPersonnel $record): int => $record->recordCount()),
                                        ]),
                                ]),
                        ]),
                ]),
        ]);
    }

    private static function actor(): BsfStaffAccount
    {
        return Filament::auth()->user()->bsfStaffAccount;
    }

    /**
     * B92: why a person on the list cannot be changed here, for the buttons' tooltips. One who has a staff account takes
     * the name and standing of the account, so those are changed through the account (Users). The roster refuses
     * the same entries.
     */
    private static function whyNotRoster(FacilityPersonnel $record): ?string
    {
        return $record->bsf_staff_account_id === null
            ? null
            : 'Managed through their staff account (Users).';
    }

    /** Correct the name, and move the person to the other list. A person with an account goes by the account's name, so only the list is theirs to change. */
    public static function editAction(): Action
    {
        return Action::make('edit')
            ->label('Edit')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (FacilityPersonnel $record): bool => ! $record->isBlocked())
            ->fillForm(fn (FacilityPersonnel $record): array => [
                'last_name' => $record->last_name,
                'first_name' => $record->first_name,
                'middle_name' => $record->middle_name,
                'suffix' => $record->suffix,
                'kind' => $record->kind->value,
                'version' => $record->version,
            ])
            ->schema(fn (FacilityPersonnel $record): array => [
                Hidden::make('version'),
                ...array_map(
                    fn ($field) => $field
                        ->disabled($record->bsf_staff_account_id !== null)
                        ->helperText($record->bsf_staff_account_id !== null ? 'Managed through their staff account (Users).' : null),
                    PersonNameFields::make(),
                ),
                Select::make('kind')
                    ->label('List')
                    ->options(collect(PersonnelKind::cases())->mapWithKeys(fn (PersonnelKind $kind): array => [$kind->value => $kind->getLabel()])->all())
                    ->selectablePlaceholder(false)
                    ->required()
                    ->helperText('Records that name this person show the corrected name. A physician is who a blood request can name as having ordered it.'),
            ])
            ->action(fn (FacilityPersonnel $record, array $data, Action $action) => self::changing($action, function () use ($record, $data): void {
                app(FacilityPersonnelRoster::class)->update(
                    $record,
                    $data,
                    PersonnelKind::from((string) $data['kind']),
                    self::actor(),
                    (int) $data['version'],
                );

                Notification::make()->title('Saved')->success()->send();
            }));
    }

    public static function linkAction(): Action
    {
        return Action::make('link')
            ->label('Tie to an account')
            ->icon(Heroicon::OutlinedLink)
            ->visible(fn (FacilityPersonnel $record): bool => ! $record->isBlocked())
            ->disabled(fn (FacilityPersonnel $record): bool => self::whyNotRoster($record) !== null)
            ->tooltip(fn (FacilityPersonnel $record): ?string => self::whyNotRoster($record))
            ->fillForm(fn (FacilityPersonnel $record): array => ['version' => $record->version])
            ->schema([
                Hidden::make('version'),
                Select::make('account')
                    ->label('Staff account')
                    ->options(fn (FacilityPersonnel $record): array => BsfStaffAccount::query()
                        ->forFacility($record->bsf_verified_id)
                        ->whereNotIn('id', FacilityPersonnel::query()->whereNotNull('bsf_staff_account_id')->select('bsf_staff_account_id'))
                        ->with('user.profile')
                        ->get()
                        ->reject(fn (BsfStaffAccount $account): bool => $account->user?->profile?->block_status === ProfileBlockStatus::Blocked)
                        ->mapWithKeys(fn (BsfStaffAccount $account): array => [$account->getKey() => (string) $account->user?->name])
                        ->all())
                    ->searchable()
                    ->required()
                    ->helperText('The name on the account is used from then on.'),
            ])
            ->action(fn (FacilityPersonnel $record, array $data, Action $action) => self::changing($action, function () use ($record, $data): void {
                $account = BsfStaffAccount::query()->findOrFail($data['account']);

                app(FacilityPersonnelRoster::class)->linkToAccount($record, $account, self::actor(), (int) $data['version']);

                Notification::make()->title('Tied to the account')->success()->send();
            }));
    }

    public static function mergeAction(): Action
    {
        return Action::make('merge')
            ->label('Merge into…')
            ->icon(Heroicon::OutlinedArrowsPointingIn)
            ->visible(fn (FacilityPersonnel $record): bool => ! $record->isBlocked())
            ->disabled(fn (FacilityPersonnel $record): bool => self::whyNotRoster($record) !== null)
            ->tooltip(fn (FacilityPersonnel $record): ?string => self::whyNotRoster($record))
            ->modalDescription('Use this when the same person was entered twice. Every record naming this entry will name the person you choose, and this entry is deleted.')
            ->fillForm(fn (FacilityPersonnel $record): array => ['version' => $record->version])
            ->schema([
                Hidden::make('version'),
                Select::make('into')
                    ->label('This person is really…')
                    ->options(fn (FacilityPersonnel $record): array => FacilityPersonnel::query()
                        ->forFacility($record->bsf_verified_id)
                        ->ofKind($record->kind)
                        ->active()
                        ->whereKeyNot($record->getKey())
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->required(),
            ])
            ->requiresConfirmation()
            ->action(fn (FacilityPersonnel $record, array $data, Action $action) => self::changing($action, function () use ($record, $data): void {
                $into = FacilityPersonnel::query()->findOrFail($data['into']);

                app(FacilityPersonnelRoster::class)->merge($record, $into, self::actor(), (int) $data['version']);

                Notification::make()->title('Merged')->success()->send();
            }));
    }

    public static function blockAction(): Action
    {
        return Action::make('block')
            ->label('Block')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            // A person with an account is stopped through the account (Users), not here.
            ->visible(fn (FacilityPersonnel $record): bool => ! $record->isBlocked())
            ->disabled(fn (FacilityPersonnel $record): bool => self::whyNotRoster($record) !== null)
            ->tooltip(fn (FacilityPersonnel $record): ?string => self::whyNotRoster($record))
            ->requiresConfirmation()
            ->modalDescription('They will no longer be offered and cannot be chosen for a step or a request. Records that already name them are kept.')
            ->fillForm(fn (FacilityPersonnel $record): array => ['version' => $record->version])
            ->schema([Hidden::make('version')])
            ->action(fn (FacilityPersonnel $record, array $data, Action $action) => self::changing($action, function () use ($record, $data): void {
                app(FacilityPersonnelRoster::class)->block($record, self::actor(), (int) $data['version']);

                Notification::make()->title('Blocked')->success()->send();
            }));
    }

    public static function unblockAction(): Action
    {
        return Action::make('unblock')
            ->label('Unblock')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->visible(fn (FacilityPersonnel $record): bool => $record->isBlocked())
            ->requiresConfirmation()
            ->fillForm(fn (FacilityPersonnel $record): array => ['version' => $record->version])
            ->schema([Hidden::make('version')])
            ->action(fn (FacilityPersonnel $record, array $data, Action $action) => self::changing($action, function () use ($record, $data): void {
                app(FacilityPersonnelRoster::class)->unblock($record, self::actor(), (int) $data['version']);

                Notification::make()->title('Unblocked')->success()->send();
            }));
    }

    /**
     * Runs a change; if the entry was changed by someone else since the modal opened, the
     * modal closes with a notice instead of overwriting their change. Other refusals (a name
     * already taken, say) are left to show on the field.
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
