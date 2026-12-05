<?php

namespace App\Filament\Resources\Audit;

use App\Enums\AuditCategory;
use App\Models\Audit;
use App\Models\BloodServiceFacility;
use App\Models\User;
use App\Services\Access\GrantableAccess;
use App\Support\AuditMasking;
use App\Support\Label;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class AuditTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->moment()
                    ->sortable(),

                TextColumn::make('action.code')
                    ->label('Action')
                    ->badge()
                    ->color('gray')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('action', fn (Builder $action) => $action->where('code', 'like', '%'.Label::toCode($search).'%'))),

                TextColumn::make('action.category')
                    ->label('Category')
                    ->badge()
                    ->toggleable(),

                TextColumn::make('subject')
                    ->label('Subject')
                    ->state(fn (Audit $record): string => $record->subjectSummary())
                    ->url(fn (Audit $record): ?string => AuditLinks::subject($record, Filament::auth()->user()))
                    ->description(fn (Audit $record): ?string => Str::limit((string) AuditMasking::descriptionFor($record, Filament::auth()->user()), 75))
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable(),

                TextColumn::make('actor.name')
                    ->label('Actor')
                    ->placeholder('System')
                    ->url(fn (Audit $record): ?string => AuditLinks::actor($record, Filament::auth()->user()))
                    // Use ->getLabel() if your Enum implements HasLabel, otherwise use ->value
                    ->description(fn (Audit $record): ?string => $record->actor_role?->getLabel() ?? $record->actor_role?->value)
                    ->toggleable(),

                IconColumn::make('is_system')
                    ->label('System')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('action_id')
                    ->label('Action type')
                    ->relationship('action', 'code')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('category')
                    ->label('Category')
                    ->options(AuditCategory::class)
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, string $category): Builder => $query->whereHas(
                            'action',
                            fn (Builder $query): Builder => $query->where('category', $category),
                        ),
                    )),

                Filter::make('created_at')
                    ->label('Date range')
                    ->schema([
                        DatePicker::make('created_from'),
                        DatePicker::make('created_until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(
                            $data['created_from'],
                            fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '>=', $date),
                        )
                        ->when(
                            $data['created_until'],
                            fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '<=', $date),
                        )),

                TernaryFilter::make('is_system')
                    ->label('System-triggered'),

                // B86: set by the "View audit trail" link on a person's page, so it has no field of its own.
                Filter::make('person')
                    ->schema([Hidden::make('user')])
                    ->query(fn (Builder $query, array $data): Builder => blank($data['user'] ?? null)
                        ? $query
                        : self::personTrail($query, $data['user']))
                    ->indicateUsing(fn (array $data): ?string => blank($data['user'] ?? null)
                        ? null
                        : 'Person: '.(self::person($data['user'])?->name ?? 'unknown')),

                // B87: set by the "View audit trail" link on a facility's page.
                Filter::make('facility')
                    ->schema([Hidden::make('bsf')])
                    ->query(fn (Builder $query, array $data): Builder => blank($data['bsf'] ?? null)
                        ? $query
                        : self::facilityTrail($query, $data['bsf']))
                    ->indicateUsing(fn (array $data): ?string => blank($data['bsf'] ?? null)
                        ? null
                        : 'Facility: '.(self::facility($data['bsf'])?->display_name ?? 'unknown')),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * The account a person filter names, or null when there is none (a stale link) or the viewer is not an app
     * administrator: the facility audit view shares this table, and a link must not name an account to a facility.
     */
    public static function person(mixed $id): ?User
    {
        return is_numeric($id) && self::viewerIsAppAdmin()
            ? User::query()->with('profile')->find($id)
            : null;
    }

    /** B87: the facility a facility filter names; null for a stale link or a viewer who is not an app administrator. */
    public static function facility(mixed $id): ?BloodServiceFacility
    {
        return is_numeric($id) && self::viewerIsAppAdmin()
            ? BloodServiceFacility::query()->find($id)
            : null;
    }

    private static function viewerIsAppAdmin(): bool
    {
        return app(GrantableAccess::class)->isActiveAppAdmin(Filament::auth()->user());
    }

    /** B87: one facility's trail; one that does not exist has none, rather than showing every row. */
    private static function facilityTrail(Builder $query, mixed $id): Builder
    {
        $facility = self::facility($id);

        return $facility === null ? $query->whereRaw('1 = 0') : $query->aboutFacility($facility->getKey());
    }

    /** B86: one person's trail; a person who does not exist has none, rather than showing every row. */
    private static function personTrail(Builder $query, mixed $id): Builder
    {
        $user = self::person($id);

        return $user === null ? $query->whereRaw('1 = 0') : $query->involvingUser($user);
    }
}
