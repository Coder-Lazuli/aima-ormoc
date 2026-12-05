<?php

namespace App\Filament\Resources\Audit;

use App\Filament\Resources\Audit\Pages\ListAudits;
use App\Filament\Resources\Audit\Pages\ViewAudit;
use App\Models\Audit;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class AuditResource extends Resource
{
    protected static ?string $model = Audit::class;

    protected static ?string $slug = 'audit';

    protected static ?string $navigationLabel = 'Audit Log';

    protected static ?string $modelLabel = 'audit event';

    protected static ?string $pluralModelLabel = 'audit events';

    protected static ?string $recordTitleAttribute = 'description';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static UnitEnum|string|null $navigationGroup = 'Audit & Compliance';

    protected static ?int $navigationSort = 1;

    public static function table(Table $table): Table
    {
        return AuditTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AuditInfolist::configure($schema);
    }

    /**
     * The description may carry personal information and must not drive the
     * breadcrumb or the View heading. Fall back to a mask-safe identifier
     * built from the action code and the subject summary.
     */
    public static function getRecordTitle(?Model $record): string
    {
        if ($record === null) {
            return static::getTitleCaseModelLabel();
        }

        $subject = $record->subjectSummary();

        $title = $record->action?->code;

        if ($subject !== '—') {
            $title = $title === null ? $subject : "Audit #{$record->id}";
        }

        return $title ?? static::getTitleCaseModelLabel();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAudits::route('/'),
            'view' => ViewAudit::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->visibleTo(Filament::auth()->user())
            ->with(['actor.profile', 'action']);

        $subjectTypes = (clone $query)
            ->toBase()
            ->distinct()
            ->pluck('subject_type')
            ->filter();

        foreach (
            [
                'users' => 'subjectUser.profile',
                'blood_service_facilities' => ['subjectFacility.verified', 'subjectFacility.unverified'],
                'bsf_verified' => 'subjectBsfVerified',
                'bsf_unverified' => 'subjectBsfUnverified',
                'profiles' => 'subjectProfile.user',
            ] as $subjectType => $relation
        ) {
            if ($subjectTypes->contains($subjectType)) {
                $query->with($relation);
            }
        }

        return $query;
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
