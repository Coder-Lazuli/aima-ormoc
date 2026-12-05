<?php

namespace App\Filament\Facility\Resources\Donors;

use App\Enums\DonationAttemptStatus;
use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Resources\Donors\Pages\ListDonors;
use App\Filament\Facility\Resources\Donors\Pages\ViewDonor;
use App\Filament\Facility\Resources\Donors\RelationManagers\DonationAttemptsRelationManager;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Support\GeoSql;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class DonorResource extends Resource
{
    protected static ?string $model = Donor::class;

    /**
     * Donors have no bsf_verified_id (like audits), so the default tenancy
     * scoping would throw. Tenancy is disabled and access is enforced by
     * DonorPolicy, which is blood-bank-only (R4.4). Donors are not owned by
     * any facility — the directory spans the whole network, and distance is
     * the only facility-relative axis.
     */
    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'donors';

    protected static ?string $navigationLabel = 'Donor directory';

    protected static UnitEnum|string|null $navigationGroup = 'Donors';

    protected static ?string $modelLabel = 'donor';

    protected static ?string $pluralModelLabel = 'donors';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return Filament::auth()->user()?->can('viewAny', Donor::class) ?? false;
    }

    public static function table(Table $table): Table
    {
        return DonorTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            DonationAttemptsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDonors::route('/'),
            // R8.1: the destination for a scanned donor code with no attempt in
            // progress. Read-only; there is no edit page on this resource.
            'view' => ViewDonor::route('/{record}'),
        ];
    }

    /**
     * The whole directory query: profile join for name search and ordering,
     * the R4.4 distance join, and the eager loads the contact column reads.
     * Composed here rather than in DonorTable so the joins are declared once.
     */
    public static function getEloquentQuery(): Builder
    {
        $tenant = Filament::getTenant();

        $liveLocation = DB::table('consented_donor_live_barangay_locs')
            ->join('consented_livetracking_donor_accs', 'consented_livetracking_donor_accs.id', '=', 'consented_donor_live_barangay_locs.consented_donor_acc_id')
            ->join('donor_accounts', 'donor_accounts.id', '=', 'consented_livetracking_donor_accs.donor_acc_id')
            ->join('users', 'users.id', '=', 'donor_accounts.user_id')
            ->select('users.profile_id', 'consented_donor_live_barangay_locs.live_barangay_id');

        return parent::getEloquentQuery()
            ->select('donors.*')
            // B75: the bank that recorded the donor's deferral, so only that bank reads its severity
            // (DonorAvailability). Unscoped, since the tenancy scope would narrow it to the viewer's own.
            ->addSelect(['deferral_blood_bank_id' => DonationAttempt::query()
                ->withoutGlobalScopes()
                ->select('blood_bank_id')
                ->whereColumn('donation_attempts.id', 'donors.deferral_source_attempt_id')
                ->limit(1)])
            // R2.2: a blocked profile withdrew consent to processing, so it is not
            // listed and its contacts are not shown. A deactivated or suspended
            // account only limits the donor's own access and notifications: banks
            // can still see and contact them personally.
            ->whereHas('profile', fn (Builder $profile): Builder => $profile
                ->where('block_status', ProfileBlockStatus::Active->value))
            ->leftJoin('profiles', 'profiles.id', '=', 'donors.profile_id')
            ->leftJoinSub($liveLocation, 'live_location', 'live_location.profile_id', '=', 'profiles.id')
            ->when($tenant?->latitude !== null && $tenant?->longitude !== null, function (Builder $query) use ($tenant): Builder {
                // R3.4/R4.4: straight-line distance from the viewing facility to
                // the centroid of the donor's live barangay (if consented) or
                // home barangay. The facility's position is a bound parameter.
                [$distance, $bindings] = self::distanceExpression($tenant);
                [$rank, $rankBindings] = self::availabilityRank();

                // Only a donor who is available has a distance worked out: one who is currently
                // donating or deferred is not someone to reach out to, so the column stays empty.
                return $query
                    ->leftJoin('barangays_registered as distance_barangay', 'distance_barangay.id', '=', DB::raw('COALESCE(live_location.live_barangay_id, profiles.barangay_id)'))
                    ->selectRaw("CASE WHEN {$rank} = 0 THEN {$distance} END as distance_km", [...$rankBindings, ...$bindings]);
            })
            // Whether the donor has an attempt in progress, and whether it is at the viewing bank (B75: only
            // that bank reads "Currently donating"; any other reads "Not available").
            ->withExists(['donationAttempts as has_open_attempt' => fn (Builder $attempt): Builder => $attempt
                ->whereIn('status', DonationAttemptStatus::openValues())])
            ->withExists(['donationAttempts as open_attempt_here' => fn (Builder $attempt): Builder => $attempt
                ->whereIn('status', DonationAttemptStatus::openValues())
                ->where('blood_bank_id', $tenant?->getKey())])
            // The last completed donation, for "Recently donated" and the day they may give again.
            ->withMax(['donationAttempts as last_donated_at' => fn (Builder $attempt): Builder => $attempt
                ->where('status', DonationAttemptStatus::Donated->value)], 'ended_at')
            ->with(['profile', 'user.contacts', 'user.donorAccount', 'claimedContacts' => fn ($query) => $query
                ->with('contact')]);
    }

    /**
     * The directory's order. Groups first: available donors (nearest first, to the 0.01 km shown),
     * then donors who cannot give now and have a date they may again (a temporary deferral or a
     * recent donation, whoever is eligible again soonest first), then those with none (an attempt
     * in progress, an indefinite or permanent deferral). Among available donors at the same
     * distance, those with a blood type on record come before those without; so do donors in the
     * last group. Alphabetical by name (first name, then last) is the backbone under every tie.
     * The order says nothing of why a donor cannot give, so it is the same for every bank (B75).
     *
     * The table applies this by default and whenever the distance column is sorted, in either
     * direction: only the order of distances changes, never which group a donor is in.
     */
    public static function orderNearestThenAvailable(Builder $query, string $direction = 'asc'): Builder
    {
        $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';
        $tenant = Filament::getTenant();

        [$rank, $rankBindings] = self::availabilityRank();

        $query->orderByRaw("{$rank} asc", $rankBindings);

        if ($tenant?->latitude !== null && $tenant?->longitude !== null) {
            [$distance, $bindings] = self::distanceExpression($tenant);

            // Only an available donor has a distance; a missing one goes last among them.
            $shown = "CASE WHEN {$rank} = 0 THEN ROUND({$distance}, 2) END";
            $shownBindings = [...$rankBindings, ...$bindings];

            $query->orderByRaw("({$shown}) IS NULL asc", $shownBindings)
                ->orderByRaw("{$shown} {$direction}", $shownBindings);
        }

        // At the same distance, a known blood type before an unknown one; the same inside the
        // group with no date, whose donors all tie on having no distance.
        $query->orderByRaw(
            "CASE WHEN {$rank} IN (0, 2) AND (donors.blood_type IS NULL OR donors.rh_factor IS NULL) THEN 1 ELSE 0 END asc",
            $rankBindings,
        );

        // A temporary deferral and a recent donation are one group: soonest eligible first.
        [$eligibleOn, $eligibleBindings] = self::eligibleOnExpression();

        $query->orderByRaw("CASE WHEN {$rank} = 1 THEN {$eligibleOn} END asc", [...$rankBindings, ...$eligibleBindings]);

        return $query
            ->orderBy('profiles.first_name')
            ->orderBy('profiles.last_name')
            ->orderBy('profiles.middle_name')
            ->orderBy('donors.id');
    }

    /**
     * 0 available, 1 cannot give now but has a date they may again (a temporary deferral in force
     * or a donation inside the donation interval), 2 cannot give now and has none (an indefinite or
     * permanent deferral, or an attempt in progress). Reads the same facts as the Availability
     * column, in the same precedence: a deferral in force first, then an attempt in progress, then
     * a donation inside the interval. A temporary deferral stops on its date.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function availabilityRank(): array
    {
        $open = collect(DonationAttemptStatus::openValues())
            ->map(fn (string $status): string => "'{$status}'")
            ->implode(', ');

        // The earliest instant a donation still blocks today (Donor's interval, by date).
        $mark = now()->startOfDay()->subDays(Donor::DONATION_INTERVAL_DAYS)->addDay()->toDateTimeString();

        return [
            "CASE
                WHEN donors.deferral_status IN ('PERMANENT', 'INDEFINITE') THEN 2
                WHEN donors.deferral_status = 'TEMPORARY' AND DATE(donors.deferred_until) > ? THEN 1
                WHEN EXISTS (SELECT 1 FROM donation_attempts WHERE donation_attempts.donor_id = donors.id AND donation_attempts.status IN ({$open})) THEN 2
                WHEN EXISTS (SELECT 1 FROM donation_attempts WHERE donation_attempts.donor_id = donors.id AND donation_attempts.status = 'DONATED' AND donation_attempts.ended_at >= ?) THEN 1
                ELSE 0
            END",
            [now()->toDateString(), $mark],
        ];
    }

    /**
     * The day a donor in a temporary deferral or inside the donation interval may donate again:
     * the later of the two, as Donor::standing() reads them.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function eligibleOnExpression(): array
    {
        $days = Donor::DONATION_INTERVAL_DAYS;

        return [
            "GREATEST(
                COALESCE(CASE WHEN donors.deferral_status = 'TEMPORARY' AND DATE(donors.deferred_until) > ? THEN DATE(donors.deferred_until) END, '1970-01-01'),
                COALESCE(DATE_ADD(DATE((SELECT MAX(last_donation.ended_at) FROM donation_attempts AS last_donation WHERE last_donation.donor_id = donors.id AND last_donation.status = 'DONATED')), INTERVAL {$days} DAY), '1970-01-01')
            )",
            [now()->toDateString()],
        ];
    }

    /**
     * Record binding resolves by the model key alone, so it gets the bare model
     * query, not the directory query. Filament's binding is an unqualified
     * `where id = ?`, which the directory's joins make ambiguous (`profiles`,
     * `donor_accounts`, `users` all have an `id`), and the view page reads
     * nothing from the joins anyway.
     */
    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return Donor::query();
    }

    /**
     * @return array{0: string, 1: list<float>} SQL and bindings for the distance
     *                                          from the given facility to the donor's resolved barangay
     */
    public static function distanceExpression(Model $facility): array
    {
        return GeoSql::distanceKm(
            'distance_barangay.latitude',
            'distance_barangay.longitude',
            (float) $facility->latitude,
            (float) $facility->longitude,
        );
    }

    public static function canCreate(): bool
    {
        return Filament::auth()->user()?->can('create', Donor::class) ?? false;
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
        return $record->profile?->full_name ?? 'Donor';
    }
}
