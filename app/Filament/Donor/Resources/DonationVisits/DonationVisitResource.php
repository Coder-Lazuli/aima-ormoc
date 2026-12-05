<?php

namespace App\Filament\Donor\Resources\DonationVisits;

use App\Enums\DonorAccountStatus;
use App\Models\DonationAttempt;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class DonationVisitResource extends Resource
{
    protected static ?string $model = DonationAttempt::class;

    protected static ?string $slug = 'donation-visits';

    protected static ?string $modelLabel = 'donation visit';

    protected static bool $shouldRegisterNavigation = false;

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->donorAccount?->active_status === DonorAccountStatus::Active;
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny();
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

    public static function getEloquentQuery(): Builder
    {
        $user = Filament::auth()->user();

        return parent::getEloquentQuery()
            ->select(['id', 'ended_at'])
            ->whereIn('donor_id', $user->donor()->select('donors.id'));
    }

    public static function getGloballySearchableAttributes(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return ['view' => Pages\ViewDonationVisit::route('/{record}')];
    }
}
