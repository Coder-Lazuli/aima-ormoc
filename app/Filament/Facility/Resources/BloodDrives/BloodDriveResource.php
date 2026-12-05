<?php

namespace App\Filament\Facility\Resources\BloodDrives;

use App\Filament\Facility\Resources\BloodDrives\Pages\CreateBloodDrive;
use App\Filament\Facility\Resources\BloodDrives\Pages\ListBloodDrives;
use App\Filament\Facility\Resources\BloodDrives\Pages\ViewBloodDrive;
use App\Models\BloodDrive;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * R5.3 — the facility panel's blood drive screens.
 *
 * There is deliberately no Edit page. R5.3-EX12 makes schedule and venue
 * editable only while nothing links to the drive and it has not finished, and
 * R5.3-EX9/EX10 make cancellation and its reversal their own decisions rather
 * than field values — so every mutation on a drive is a distinct action with its
 * own timeline entry, not a form save. A single Edit page would flatten seven
 * actions into one update and lose the history the requirement is built around.
 *
 * `canDelete` is false for the same reason: R5.3 enumerates seven mutating
 * actions and deletion is not one of them. Cancellation, plus its reversal, is
 * how a drive stops being live.
 *
 * The list is **not** tenant-scoped to the host. R5.3-TAC10 gives a partner
 * facility a real, if narrow, view of a drive it partners on, and the unified
 * domain log (R7.5) reads the same rule — so the query here returns the drives a
 * facility hosts *or* has been invited to, and the timeline scope on the view
 * page narrows the rows further. `BloodDrivePolicy` decides who may see the list
 * at all; the row-level narrowing is `BloodDriveTimeline::scopeVisibleTo()`.
 */
class BloodDriveResource extends Resource
{
    protected static ?string $model = BloodDrive::class;

    /**
     * A drive is not owned by its host in the sense Filament's tenancy scoping
     * expects, so the default is off and {@see getEloquentQuery()} does the
     * scoping explicitly.
     *
     * Two reasons, both structural rather than stylistic:
     *
     *  - the panel's tenancy config names `bsfVerified` as the ownership
     *    relationship, and `blood_drives` has no such column — its host is
     *    `headed_by_verified_bsf`. Leaving the scope on throws a
     *    LogicException the moment the resource is queried.
     *  - even with a matching name, a drive is legitimately visible to a
     *    facility that only *partners* on it (R5.3-TAC10). A tenancy scope is
     *    "this record belongs to the tenant"; a partnership is not that, and no
     *    `whereBelongsTo` expresses it.
     *
     * The same choice `DonorResource` makes, for the same second reason.
     */
    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'blood-drives';

    protected static ?string $navigationLabel = 'Blood drives';

    protected static UnitEnum|string|null $navigationGroup = 'Blood drives';

    protected static ?string $modelLabel = 'blood drive';

    protected static ?string $pluralModelLabel = 'blood drives';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 2;

    /**
     * R5.3-EX1: hosting is organisational, so any verified facility may hold a
     * drive — `BLOOD_BANK` or `BLOOD_STATION` alike. What a station may not do
     * is *record* a donation, and that is the separate bank-only axis in
     * `StartDonationAttemptAction` (R4.4).
     */
    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->can('viewAny', self::getModel()) ?? false;
    }

    /**
     * Every drive the acting facility hosts or has been invited to.
     *
     * Stated explicitly rather than leaning on Filament's tenancy scope: drives
     * are not owned by their host in the sense the scope expects — a partner
     * legitimately sees one it has not accepted yet, and nothing else — and
     * `blood_drives` has no `bsf_verified_id` column for the default scope to
     * key on.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with(['headedBy', 'partners.partnerBsf'])
            ->withCount('willingDonorsWithActiveAccounts');

        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if ($staff === null) {
            // Fail closed rather than showing the whole network's drives to a
            // signed-in user with no staff account behind them.
            return $query->whereRaw('1 = 0');
        }

        $facilityId = $staff->bsf_verified_id;

        return $query->where(function (Builder $q) use ($facilityId): void {
            $q->where('headed_by_verified_bsf', $facilityId)
                ->orWhereHas(
                    'partners',
                    fn (Builder $partner): Builder => $partner->where('partner_bsf_id', $facilityId),
                );
        });
    }

    public static function table(Table $table): Table
    {
        return BloodDrivesTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return BloodDriveInfolist::configure($schema);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBloodDrives::route('/'),
            'create' => CreateBloodDrive::route('/create'),
            'view' => ViewBloodDrive::route('/{record}'),
        ];
    }

    /**
     * R5.3-EX2: creating a drive is a mutating action, so it needs an
     * ADMINISTRATOR at the host, which is the policy's `create()`, reached here
     * rather than duplicated.
     */
    public static function canCreate(): bool
    {
        return Filament::auth()->user()?->can('create', self::getModel()) ?? false;
    }

    /**
     * R5.3-EX2 again, for the same reason as `canCreate()`: there is no Edit
     * page, so this only gates whether the mutation actions are offered at all.
     * Each action additionally authorizes against the policy itself.
     */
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

    /** The record's crumb: what staff call it, without changing the page's own heading. */
    public static function breadcrumbRecordTitle(Model $record): string
    {
        return $record->venue_name;
    }
}
