<?php

namespace App\Filament\Facility\Resources\ScarcityThresholds;

use App\Filament\Facility\Resources\ScarcityThresholds\Pages\ListScarcityThresholds;
use App\Models\BsfScarcityThreshold;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * R5.4 / R8.1 — the facility's own scarcity configuration and the live labels
 * it produces.
 *
 * One list does both jobs on purpose: an administrator setting a threshold
 * needs to see the count they are setting it against, and the label that count
 * currently produces, in the same place. Splitting them would mean the person
 * making the decision could not see its consequence.
 *
 * The rows are read-mostly. `canEdit` is policy-driven, so a plain staff
 * account sees the list and its labels but no edit action, and nothing is
 * creatable or deletable.
 */
class BsfScarcityThresholdResource extends Resource
{
    protected static ?string $model = BsfScarcityThreshold::class;

    /**
     * Named for the panel's `ownershipRelationship`, so the default tenancy
     * scoping confines the list to the signed-in facility's own 32 rows.
     */
    protected static ?string $tenantOwnershipRelationshipName = 'bsfVerified';

    protected static ?string $slug = 'scarcity-thresholds';

    protected static ?string $navigationLabel = 'Scarcity thresholds';

    /**
     * Reached from the facility menu in the top bar, beside Unverified facilities,
     * not from the sidebar: it is configuration, set once and rarely revisited,
     * and the first-login setup hold sends the administrator here directly.
     */
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = 'scarcity threshold';

    protected static ?string $pluralModelLabel = 'scarcity thresholds';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->can('viewAny', self::getModel()) ?? false;
    }

    /**
     * Custody-equivalent scoping, stated explicitly rather than left to
     * Filament's tenancy global scope.
     *
     * The panel registers that scope per-model at boot for the models it
     * discovers, so whether it lands on a given model depends on registration
     * order — and getting it wrong here would show one facility another
     * facility's thresholds rather than fail visibly. BloodUnitResource
     * already takes this approach for the same reason.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with('updatedBy');

        $tenant = Filament::getTenant();

        if ($tenant !== null) {
            $query->whereBelongsTo($tenant, 'bsfVerified');
        }

        return $query;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListScarcityThresholds::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Policy-driven rather than hard-coded false: the ADMINISTRATOR case is
     * the whole point of the screen, and the gate belongs in one place.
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
}
