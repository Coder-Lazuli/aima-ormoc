<?php

namespace App\Filament\Facility\Resources\Audits;

use App\Filament\Facility\Resources\Audits\Pages\ListFacilityAudits;
use App\Filament\Facility\Resources\Audits\Pages\ViewFacilityAudit;
use App\Filament\Resources\Audit\AuditInfolist;
use App\Filament\Resources\Audit\AuditResource;
use App\Filament\Resources\Audit\AuditTable;
use App\Models\Audit;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class FacilityAuditResource extends Resource
{
    protected static ?string $model = Audit::class;

    /**
     * Ad-hoc visibility, not tenant columns: Audit has no bsf_verified_id
     * and no bsfVerified() relation (that relationship lives on
     * bsf_staff_accounts). The default tenancy scoping would throw, so it is
     * disabled and ownership is enforced inside getEloquentQuery().
     */
    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'audit';

    protected static ?string $navigationLabel = 'Audit Log';

    protected static UnitEnum|string|null $navigationGroup = 'Audit & Compliance';

    protected static ?string $modelLabel = 'audit event';

    protected static ?string $pluralModelLabel = 'audit events';

    protected static ?string $recordTitleAttribute = 'description';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->bsfStaffAccount !== null;
    }

    public static function table(Table $table): Table
    {
        return AuditTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AuditInfolist::configure($schema);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFacilityAudits::route('/'),
            'view' => ViewFacilityAudit::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->visibleTo(Filament::auth()->user())
            ->with(['actor', 'action']);

        $subjectTypes = (clone $query)
            ->toBase()
            ->distinct()
            ->pluck('subject_type')
            ->filter();

        foreach (
            [
                'users' => 'subjectUser.profile',
                'blood_service_facilities' => 'subjectFacility',
                'bsf_verified' => 'subjectBsfVerified',
                'bsf_unverified' => 'subjectBsfUnverified',
                'profiles' => 'subjectProfile',
            ] as $subjectType => $relation
        ) {
            if ($subjectTypes->contains($subjectType)) {
                $query->with($relation);
            }
        }

        return $query;
    }

    /**
     * The description may carry personal information and must not drive the
     * breadcrumb or the View heading. Delegate to the admin resource's
     * mask-safe implementation.
     */
    public static function getRecordTitle(?Model $record): string
    {
        return AuditResource::getRecordTitle($record);
    }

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
