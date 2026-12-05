<?php

namespace App\Filament\Facility\Resources\DonationAttempts;

use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ChangeDonationTarget;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ListDonationAttempts;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ManageDonationAttempt;
use App\Filament\Facility\Resources\DonationAttempts\Pages\RecordDonationAttempt;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ViewDonationAttempt;
use App\Models\DonationAttempt;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class DonationAttemptResource extends Resource
{
    protected static ?string $model = DonationAttempt::class;

    /**
     * R4.1 attempts are scoped to the blood bank holding them (blood_bank_id).
     * The panel's ownership relationship is 'bsfVerified'; overriding the name
     * per-resource keeps the existing bloodBank() relation as the tenancy
     * pivot without touching the domain model.
     */
    protected static ?string $tenantOwnershipRelationshipName = 'bloodBank';

    protected static ?string $slug = 'donation-attempts';

    protected static ?string $navigationLabel = 'Donations';

    protected static UnitEnum|string|null $navigationGroup = 'Donors';

    protected static ?string $modelLabel = 'donation';

    protected static ?string $pluralModelLabel = 'donations';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    // First in Donors, ahead of the Donor directory.
    protected static ?int $navigationSort = 1;

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->can('viewAny', DonationAttempt::class) ?? false;
    }

    public static function table(Table $table): Table
    {
        return DonationAttemptTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDonationAttempts::route('/'),
            // R4.1: record an attempt for whoever is at the desk. Before the {record}
            // routes, so the path is not read as a record.
            'record' => RecordDonationAttempt::route('/record'),
            // The old "Run donation" address: it only redirects to the attempt's page, so
            // links and bookmarks made before the wizard went still land.
            'manage' => ManageDonationAttempt::route('/{record}/manage'),
            // R4.1: where the donation goes, changed one step at a time.
            'change-target' => ChangeDonationTarget::route('/{record}/change-target'),
            'view' => ViewDonationAttempt::route('/{record}'),
        ];
    }

    /**
     * The Donations list: never a blocked donor's attempts, ended ones included (R2.2). A single attempt
     * still resolves by its address (getRecordRouteBindingEloquentQuery()) so the policy can decide who may
     * open it: administrators who may lift the block, read-only.
     */
    public static function getEloquentQuery(): Builder
    {
        return static::attemptsQuery()
            ->whereDoesntHave('donor.profile', fn (Builder $profile): Builder => $profile
                ->where('block_status', ProfileBlockStatus::Blocked->value));
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return static::attemptsQuery();
    }

    private static function attemptsQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with([
                'donor.profile',
                'bloodBank',
                'walkinIntendedBsf',
                // Read by the list's blood type column via blockedReason(): the request, the slots it still waits for
                // and the facility that asked (B93). Without them that column is a per-row query;
                // `it('does not load the request per row...')` fails without this line.
                'request.units',
                'request.fromBsfVerified',
            ]);
    }

    public static function canCreate(): bool
    {
        return Filament::auth()->user()?->can('create', DonationAttempt::class) ?? false;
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

    /** The record's crumb: what staff call it, without changing the page's own heading. */
    public static function breadcrumbRecordTitle(Model $record): string
    {
        return $record->donor?->profile?->full_name ?? 'Donation attempt';
    }
}
