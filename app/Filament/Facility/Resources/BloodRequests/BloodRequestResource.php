<?php

namespace App\Filament\Facility\Resources\BloodRequests;

use App\Filament\Facility\Resources\BloodRequests\Pages\CreateBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\Pages\EditBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\Pages\IssueRequestUnits;
use App\Filament\Facility\Resources\BloodRequests\Pages\ListBloodRequests;
use App\Filament\Facility\Resources\BloodRequests\Pages\ListNetworkBloodRequests;
use App\Filament\Facility\Resources\BloodRequests\Pages\ManageRequestUnits;
use App\Filament\Facility\Resources\BloodRequests\Pages\ReturnRequestUnits;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Models\BloodRequest;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Support\ShortCode;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

use function Filament\Support\original_request;

/**
 * R5.1's staff surface: record a physician's request, and publish it once
 * outside help is genuinely needed.
 *
 * Read-only apart from the page's own actions (publish, cancel) and the Edit request form (emergency flag, physician, patient,
 * blood type; EditBloodRequestAction), because slot progress is derived by the recomputer rather than set.
 *
 * The one resource in this panel that is NOT tenancy-scoped, and deliberately
 * so: a published request is readable network-wide, which a
 * from_verified_bsf_id = tenant scope would forbid. AppServiceProvider::boot()
 * calls scopeToTenant(false) for this resource, and getEloquentQuery applies
 * BloodRequestVisibility's rule instead - which is the correct scope, since
 * tenancy knows nothing about published_at.
 *
 * from_verified_bsf_id is still set from the acting staff account rather than
 * from the tenant, by CreateBloodRequestAction. R5.1 makes it a denormalized
 * copy of requested_by's own facility and app-enforces the two to agree, so
 * the account is the authority, not the tenant the request happens to be
 * viewed under.
 */
class BloodRequestResource extends Resource
{
    protected static ?string $model = BloodRequest::class;

    /**
     * R5.1: this resource opts out of Filament's tenancy scope, and the
     * opt-out has to be declared here rather than made through
     * Resource::scopeToTenant(false).
     *
     * BelongsToTenant declares `protected static bool $isScopedToTenant` on
     * Resource, and no resource redeclares it, so that static is a single
     * shared value across every resource in the application. Calling
     * scopeToTenant(false) - however it is spelled, and from a service
     * provider boot just as much as from a resource - therefore switches off
     * tenancy scoping panel-wide, and the staff list starts showing other
     * facilities' accounts. Redeclaring the property here shadows it with a
     * value belonging to this class alone, so the opt-out stays here.
     *
     * Tenancy would be wrong for this resource regardless: it scopes to
     * from_verified_bsf_id = the tenant, but a published request is readable
     * network-wide, and publication is exactly what makes it so. Tenancy knows
     * nothing about published_at. getEloquentQuery applies
     * BloodRequestVisibility's rule instead, which is both correct and
     * stricter, since it fails closed for an account that cannot act at all.
     */
    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'blood-requests';

    protected static ?string $navigationLabel = 'Our Requests';

    protected static UnitEnum|string|null $navigationGroup = 'Blood Requests';

    protected static ?string $modelLabel = 'blood request';

    protected static ?string $pluralModelLabel = 'blood requests';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 1;

    /**
     * R5.1: two sidebar items, Our Requests and Network Requests. A request's own page belongs to whichever
     * of the two lists the request is in.
     *
     * @return array<int, NavigationItem>
     */
    public static function getNavigationItems(): array
    {
        $icon = static::getNavigationIcon();

        return [
            NavigationItem::make(static::getNavigationLabel())
                ->group(static::getNavigationGroup())
                ->icon($icon)
                ->sort(1)
                ->url(fn (): string => static::getUrl('index'))
                ->visible(fn (): bool => static::canViewAny())
                ->isActiveWhen(fn (): bool => original_request()->routeIs(static::getRouteBaseName().'.*') && ! static::onNetworkRequests()),
            NavigationItem::make('Network Requests')
                ->group(static::getNavigationGroup())
                ->icon(Heroicon::OutlinedGlobeAlt)
                ->sort(2)
                ->url(fn (): string => static::getUrl('network'))
                ->visible(fn (): bool => static::canViewAny())
                ->isActiveWhen(fn (): bool => static::onNetworkRequests()),
        ];
    }

    /**
     * The trail of a page opened for a request: the request lists (Network Requests for another facility's), the
     * request by its short code, then the wizard.
     *
     * @return array<int|string, string>
     */
    public static function wizardBreadcrumbs(BloodRequest $request, string $title): array
    {
        $own = (int) $request->from_verified_bsf_id === (int) Filament::getTenant()?->getKey();

        return [
            ...(is_string($group = static::getNavigationGroup()) ? [$group] : []),
            $own ? static::getUrl('index') : static::getUrl('network') => $own ? 'Our Requests' : 'Network Requests',
            static::getUrl('view', ['record' => $request->getKey()]) => ShortCode::of((string) $request->getKey()),
            $title,
        ];
    }

    /** The Network Requests list, or the page of a request that is another facility's (or its slot's wizard). */
    public static function onNetworkRequests(): bool
    {
        $request = original_request();

        if ($request->routeIs(static::getRouteBaseName().'.network')) {
            return true;
        }

        if (! $request->routeIs(static::getRouteBaseName().'.view')) {
            return false;
        }

        $owner = BloodRequest::query()->whereKey($request->route('record'))->value('from_verified_bsf_id');

        return $owner !== null
            && (int) $owner !== (int) Filament::auth()->user()?->bsfStaffAccount?->bsf_verified_id;
    }

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->can('viewAny', self::getModel()) ?? false;
    }

    public static function canCreate(): bool
    {
        return Filament::auth()->user()?->can('create', self::getModel()) ?? false;
    }

    public static function table(Table $table): Table
    {
        return BloodRequestTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBloodRequests::route('/'),
            'create' => CreateBloodRequest::route('/create'),
            'edit' => EditBloodRequest::route('/edit'),
            'network' => ListNetworkBloodRequests::route('/network'),
            'manage-units' => ManageRequestUnits::route('/manage-units'),
            'issue-units' => IssueRequestUnits::route('/issue-units'),
            'return-units' => ReturnRequestUnits::route('/return-units'),
            'view' => ViewBloodRequest::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with([
            'fromBsfVerified',
            'requestedBy.user',
            'units',
        ]);

        // R7.4's facility tier, and the only scoping this resource gets. It
        // fails closed for an account that cannot act at all, and otherwise
        // reads as "my facility's requests, plus everything published".
        $staff = Filament::auth()->user()?->bsfStaffAccount;

        if ($staff === null) {
            return $query->whereRaw('1 = 0');
        }

        return app(BloodRequestVisibility::class)->scopeVisibleTo($query, $staff);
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

    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    public static function canRestore(Model $record): bool
    {
        return false;
    }

    /** The record's crumb: what staff call it, without changing the page's own heading. */
    public static function breadcrumbRecordTitle(Model $record): string
    {
        return (string) $record->getKey();
    }
}
