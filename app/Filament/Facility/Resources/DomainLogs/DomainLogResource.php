<?php

namespace App\Filament\Facility\Resources\DomainLogs;

use App\Enums\BsfStaffRole;
use App\Filament\Facility\Resources\DomainLogs\Pages\ListDomainLogs;
use App\Models\DomainLog;
use App\Services\DomainLogs\DomainLogQuery;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * R7.5 — a single chronological feed over the domain logs, scoped to the
 * viewing facility.
 *
 * Tenancy is disabled for the same reason it is on FacilityAuditResource: the
 * model is a union projection with no tenant column and no tenant relation, so
 * Filament's automatic scoping has nothing to scope on. Ownership is enforced
 * instead in getEloquentQuery(), which is also where each source's own scoping
 * rule lives.
 */
class DomainLogResource extends Resource
{
    protected static ?string $model = DomainLog::class;

    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'domain-log';

    protected static ?string $navigationLabel = 'Domain Log';

    protected static UnitEnum|string|null $navigationGroup = 'Audit & Compliance';

    protected static ?string $modelLabel = 'domain event';

    protected static ?string $pluralModelLabel = 'domain events';

    protected static ?string $recordTitleAttribute = 'description';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 2;

    /**
     * R7.5 says "a BSF **admin** views their facility's domain log" — narrower
     * than R7.4's "BSF staff", and deliberately so once the drive source is in
     * the union: the host-facility clause of R5.3's visibility rule hands the
     * viewer every row of their own drives, which is exactly the history
     * (created, postponed, venue changed, cancelled, partner invited) that R5.3
     * gates behind `ADMINISTRATOR`, and the one thing it deliberately leaves a
     * plain `STAFF` account is an aggregate willing-count.
     *
     * No `suspended` check is needed: `User::canAccessPanel()` already refuses
     * the facility panel to a suspended staff account.
     */
    public static function canViewAny(): bool
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        return $staff !== null && $staff->role === BsfStaffRole::Administrator->value;
    }

    public static function table(Table $table): Table
    {
        return DomainLogTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDomainLogs::route('/'),
        ];
    }

    /**
     * The union is built as a subquery so the whole thing is one Eloquent
     * model over one result set — Filament can then paginate, sort, and filter
     * it exactly as it would a normal table.
     *
     * `recordedBy.user` is eager-loaded because the Occurred column renders the
     * recorder as its description; without this it is two queries per rendered
     * row. The same convention `FacilityAuditResource` follows for its `actor`.
     *
     * Ordering deliberately does NOT happen here. `DomainLogTable` owns it via
     * `defaultSort('occured_at', 'desc')`; a second `orderBy` applied at this
     * level would be prepended to any column the user sorts on, silently
     * making every header click a no-op.
     */
    public static function getEloquentQuery(): Builder
    {
        return DomainLog::query()
            ->fromSub(
                DomainLogQuery::unionFor(Filament::getTenant()?->getKey()),
                'domain_logs',
            )
            ->with(['recordedBy.user', 'request.fromBsfUnverified']);
    }

    /**
     * R7.5 is a read-only view. Nothing in the domain logs is created,
     * edited, or deleted from here.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canGloballySearch(): bool
    {
        return false;
    }
}
