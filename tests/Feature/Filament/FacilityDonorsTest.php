<?php

use App\Actions\BlockProfileAction;
use App\Actions\ManageDonorContactsAction;
use App\Actions\SearchProfilesForDonationAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Enums\ContactKind;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\DonationSearchBlocker;
use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Resources\Accounts\FacilityAccountResource;
use App\Filament\Facility\Resources\Accounts\Pages\ListFacilityAccounts;
use App\Filament\Facility\Resources\BlockedDonors\BlockedDonorResource;
use App\Filament\Facility\Resources\BlockedDonors\Pages\ListBlockedDonors;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ListDonationAttempts;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ViewDonationAttempt;
use App\Filament\Facility\Resources\Donors\DonorResource;
use App\Filament\Facility\Resources\Donors\Pages\ListDonors;
use App\Filament\Facility\Resources\Donors\Pages\ViewDonor;
use App\Filament\Facility\Resources\Donors\RelationManagers\DonationAttemptsRelationManager;
use App\Filament\Facility\Resources\NoAccountDonors\NoAccountDonorResource;
use App\Filament\Facility\Resources\NoAccountDonors\Pages\ListNoAccountDonors;
use App\Models\Audit;
use App\Models\BarangayRegistered;
use App\Models\BloodDrive;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\CityMunicipalityRegistered;
use App\Models\ConsentedDonorLiveBarangayLoc;
use App\Models\ConsentedLivetrackingDonorAcc;
use App\Models\Contact;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\DonorClaimedContact;
use App\Models\Profile;
use App\Models\ProvinceRegistered;
use App\Models\User;
use App\Support\BarangayReference;
use App\Support\DonorAvailability;
use Database\Factories\RegisteredLocation;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();

    $staffProfile = donorProfile(['first_name' => 'Sys', 'last_name' => 'Register']);
    $staff = User::factory()->create(['profile_id' => $staffProfile->id, 'password' => bcrypt('password'), 'status' => 'VERIFIED']);
    $tenant = donorTenant();
    donorStaffAccount($staff, $tenant, BsfStaffRole::Administrator->value);

    $this->staff = $staff;
    $this->tenant = $tenant;
    donorLogIn($staff, $tenant);
});
function donorTables(): array
{
    return [
        'audits', 'audit_action_types', 'donor_accounts', 'donors', 'donor_claimed_contacts',
        'contacts', 'donation_attempts', 'consented_donor_live_barangay_locs',
        'consented_livetracking_donor_accs',
        'bsf_staff_accounts', 'bsf_verified', 'blood_service_facilities', 'barangays_registered',
        'users', 'profiles',
    ];
}

/**
 * A barangay whose city/municipality parent actually exists.
 *
 * These tests run inside RefreshDatabase's transaction, so no seeded reference
 * data is present and a hardcoded `citymunicipality_id => 1` fails the FK.
 * The parent is created here rather than assumed, which is what makes the
 * distance assertions below able to say anything at all.
 */
function donorBarangay(string $name): BarangayRegistered
{
    // Deliberately not `static`: RefreshDatabase rolls back between tests, so
    // a memoised id outlives the row it points at and the next test's insert
    // fails the FK against a parent that no longer exists.
    $city = CityMunicipalityRegistered::query()->first()
        ?? CityMunicipalityRegistered::query()->create([
            'province_id' => ProvinceRegistered::query()->value('id')
                ?? ProvinceRegistered::query()->create(['name' => 'Leyte'])->getKey(),
            'name' => 'Ormoc',
        ]);

    return BarangayRegistered::create([
        'citymunicipality_id' => $city->getKey(),
        'name' => $name,
    ]);
}

function donorProfile(array $overrides = []): Profile
{
    return Profile::factory()->create(array_merge([
        'first_name' => 'Juan',
        'last_name' => 'Dela Cruz',
        'sex' => 'MALE',
        'birthdate' => '1990-01-01',
    ], $overrides));
}

function donorTenant(string $displayName = 'Ormoc Blood Bank', BsfKind $kind = BsfKind::BloodBank): BsfVerified
{

    return BsfVerified::factory()->create([
        'kind' => $kind->value,
        'status' => BsfStatus::Active->value,
        'display_name' => $displayName,
    ])->fresh();
}

function donorStaffAccount(User $user, BsfVerified $tenant, string $role): BsfStaffAccount
{
    return BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $tenant->id,
        'role' => $role,
        'suspended' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function donorLogIn(User $user, BsfVerified $tenant): void
{
    Auth::guard('facility')->login($user);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($tenant);
}

function makeDonor(array $profileOverrides = []): array
{
    $profile = donorProfile($profileOverrides);
    $user = User::factory()->create(['profile_id' => $profile->id, 'password' => bcrypt('password'), 'status' => 'VERIFIED']);
    $donor = Donor::factory()->create(['profile_id' => $profile->id, 'blood_type' => 'O', 'rh_factor' => 'POSITIVE']);
    $account = DonorAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'active_status' => 'ACTIVE',
        'created_at' => now(),
    ]);

    return [$donor, $user, $profile, $account];
}

function verifyContactFor(User $user, string $value, string $kind = 'EMAIL'): Contact
{
    return Contact::create([
        'contact' => $value,
        'kind' => $kind,
        'claiming_user_id' => $user->id,
        'user_claimed_at' => now(),
        'verified_at' => now(),
        'created_at' => now(),
    ]);
}

function donorAttempt(Donor $donor, DateTimeInterface $endedAt): DonationAttempt
{
    return DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => Filament::getTenant()->id,
        'status' => 'DONATED',
        'started_at' => $endedAt,
        'ended_at' => $endedAt,
    ]);
}

/** A donor whose deferral was recorded by $bank: its source attempt is where the recording bank is read from (B75). */
function donorDeferredAt(Donor $donor, BsfVerified $bank, DeferralSeverity $severity, ?DateTimeInterface $until = null): Donor
{
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $bank->id,
        'status' => DonationAttemptStatus::Deferred,
        'ended_at' => now(),
    ]);

    $donor->applyDeferral($severity, $attempt->getKey(), now(), $until);

    return $donor->fresh();
}

it('lists donors to a facility staff member', function (): void {
    [$donor] = makeDonor();

    Livewire::test(ListDonors::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$donor]);
});

it('shows a deferral\'s severity only to the bank that recorded it, and Deferred to every other bank (R4.2.4, B75)', function (): void {
    [$ours] = makeDonor(['last_name' => 'Ours']);
    [$theirs] = makeDonor(['last_name' => 'Theirs']);
    $other = donorTenant('Hidden Other Bank', BsfKind::BloodBank);

    donorDeferredAt($ours, $this->tenant, DeferralSeverity::Permanent);
    donorDeferredAt($theirs, $other, DeferralSeverity::Permanent);

    $page = Livewire::test(ListDonors::class)
        ->removeTableFilter('currently_available')
        ->assertTableColumnStateSet('deferral_status', DeferralSeverity::Permanent, $ours)
        ->assertTableColumnStateSet('deferral_status', DonorAvailability::DEFERRED, $theirs);

    // Nothing of the other bank's deferral reaches this bank: no severity, no facility, no time.
    $page->assertDontSee('Hidden Other Bank');
    expect($page->instance()->getTable()->getColumn('deferral_status')->record(DonorResource::getEloquentQuery()->whereKey($theirs->getKey())->first())->getDescriptionBelow())->toBeNull();
});

it('hides the directory from a blood station staff member (R4.4)', function (): void {
    $station = donorTenant('Ormoc Blood Station', BsfKind::BloodStation);
    $stationUser = User::factory()->create(['profile_id' => donorProfile(['last_name' => 'Station'])->id, 'password' => bcrypt('password')]);
    donorStaffAccount($stationUser, $station, BsfStaffRole::Staff->value);
    donorLogIn($stationUser, $station);

    expect(DonorResource::canViewAny())->toBeFalse();
});

it('hides the directory from a suspended staff account (R4.4)', function (): void {
    $this->staff->bsfStaffAccount->update(['suspended' => true]);

    expect(DonorResource::canViewAny())->toBeFalse();
});

it('hides the directory when the facility is not active (R4.4)', function (): void {
    $this->tenant->update(['status' => BsfStatus::Suspended->value]);

    expect(DonorResource::canViewAny())->toBeFalse();
});

it('shows the directory to an active blood bank staff member (R4.4)', function (): void {
    expect(DonorResource::canViewAny())->toBeTrue();
});

it('filters the directory by blood type and rh factor together, as one choice (R4.4)', function (): void {
    [$oPositive] = makeDonor(['last_name' => 'Opos']);
    [$aNegative] = makeDonor(['last_name' => 'Aneg']);
    [$aPositive] = makeDonor(['last_name' => 'Apos']);

    $aNegative->update(['blood_type' => 'A', 'rh_factor' => 'NEGATIVE']);
    $aPositive->update(['blood_type' => 'A', 'rh_factor' => 'POSITIVE']);

    Livewire::test(ListDonors::class)
        ->filterTable('blood_group', 'A-')
        ->assertCanSeeTableRecords([$aNegative])
        ->assertCanNotSeeTableRecords([$oPositive, $aPositive]);

    Livewire::test(ListDonors::class)
        ->filterTable('blood_group', 'O+')
        ->assertCanSeeTableRecords([$oPositive])
        ->assertCanNotSeeTableRecords([$aNegative, $aPositive]);
});

it('reads Currently donating for an attempt at this bank and Not available for one at another, Available otherwise, and a deferral in force first (R4.4, B75)', function (): void {
    [$donating] = makeDonor(['last_name' => 'Donating']);
    [$donatingElsewhere] = makeDonor(['last_name' => 'Elsewhere']);
    [$idle] = makeDonor(['last_name' => 'Idle']);
    [$deferred] = makeDonor(['last_name' => 'Deferredone']);
    [$lapsedDonating] = makeDonor(['last_name' => 'Lapseddonating']);
    $other = donorTenant('Other Bank', BsfKind::BloodBank);

    foreach ([$donating, $deferred, $lapsedDonating] as $donor) {
        DonationAttempt::factory()->create(['donor_id' => $donor->id, 'blood_bank_id' => $this->tenant->id, 'status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);
    }

    DonationAttempt::factory()->create(['donor_id' => $donatingElsewhere->id, 'blood_bank_id' => $other->id, 'status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);

    // No source attempt: the recording bank is not known, so the deferral reads as another bank's.
    $deferred->update(['deferral_status' => DeferralSeverity::Indefinite, 'deferred_until' => null]);
    $lapsedDonating->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => now()->subDay()]);

    $table = Livewire::test(ListDonors::class)
        ->removeTableFilter('currently_available')
        ->assertTableColumnStateSet('deferral_status', DonorAvailability::CURRENTLY_DONATING, $donating)
        ->assertTableColumnStateSet('deferral_status', DonorAvailability::NOT_AVAILABLE, $donatingElsewhere)
        ->assertTableColumnStateSet('deferral_status', DonorAvailability::AVAILABLE, $idle)
        ->assertTableColumnStateSet('deferral_status', DonorAvailability::DEFERRED, $deferred)
        ->assertTableColumnStateSet('deferral_status', DonorAvailability::CURRENTLY_DONATING, $lapsedDonating)
        ->instance()->getTable();

    // A lapsed deferral is not described beneath "Currently donating".
    expect($table->getColumn('deferral_status')->record(DonorResource::getEloquentQuery()->whereKey($lapsedDonating->getKey())->first())->getDescriptionBelow())->toBeNull();
});

it('puts the best way to reach a donor first: verified number, verified email, unverified number, unverified email (R4.4, R4.5)', function (): void {
    [$donor, $user] = makeDonor(['last_name' => 'Ordered']);

    foreach ([['unv@example.com', 'EMAIL'], ['09170000001', 'PHONE_NUMBER']] as [$value, $kind]) {
        Contact::create(['contact' => $value, 'kind' => $kind, 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);
    }

    verifyContactFor($user, 'ver@example.com');
    verifyContactFor($user, '+639171111111', 'PHONE_NUMBER');

    expect(array_column($donor->fresh()->contactLines(), 'value'))
        ->toBe(['+639171111111', 'ver@example.com', '09170000001', 'unv@example.com']);

    // A donor record's own claims follow the same order when there is no account contact.
    [$walkIn] = makeDonor(['last_name' => 'Claims']);
    $walkIn->user->contacts()->delete();

    foreach ([['claim@example.com', 'EMAIL'], ['09180000001', 'PHONE_NUMBER']] as [$value, $kind]) {
        $contact = Contact::create(['contact' => $value, 'kind' => $kind]);
        DonorClaimedContact::create(['contact_id' => $contact->id, 'donor_id' => $walkIn->id]);
    }

    expect(array_column($walkIn->fresh()->contactLines(), 'value'))->toBe(['09180000001', 'claim@example.com']);
});

it('filters the directory to donors who are currently eligible (R4.4/R6.3)', function (): void {
    [$firstTimer] = makeDonor(['last_name' => 'Firsttime']);
    [$deferredIndefinitely] = makeDonor(['last_name' => 'Indefinite']);
    [$deferredTemporarily] = makeDonor(['last_name' => 'Temporary']);
    [$recoveredTemporary] = makeDonor(['last_name' => 'Recovered']);
    [$justDonated] = makeDonor(['last_name' => 'Recent']);
    [$longAgo] = makeDonor(['last_name' => 'Longago']);

    $deferredIndefinitely->update(['deferral_status' => 'INDEFINITE']);
    $deferredTemporarily->update(['deferral_status' => 'TEMPORARY', 'deferred_until' => now()->addWeek()]);
    $recoveredTemporary->update(['deferral_status' => 'TEMPORARY', 'deferred_until' => now()->subDay()]);
    $justDonated->update(['deferral_status' => 'PERMANENT']);
    $justDonated->update(['deferral_status' => null]);

    donorAttempt($justDonated, now()->subDays(10));
    donorAttempt($longAgo, now()->subDays(200));

    Livewire::test(ListDonors::class)
        ->filterTable('currently_available', true)
        ->assertCanSeeTableRecords([$firstTimer, $recoveredTemporary, $longAgo])
        ->assertCanNotSeeTableRecords([$deferredIndefinitely, $deferredTemporarily, $justDonated]);
});

/**
 * A barangay whose centroid sits roughly $km kilometres due north of the
 * viewing facility, plus the straight-line distance PHP computes for it.
 *
 * @return array{0: BarangayRegistered, 1: float}
 */
function barangayNorthOfTenant(string $name, float $km): array
{
    $tenant = test()->tenant;
    $latitude = $tenant->latitude + ($km / 111.195);

    $barangay = BarangayRegistered::create([
        'citymunicipality_id' => RegisteredLocation::cityId(),
        'name' => $name,
        'latitude' => $latitude,
        'longitude' => $tenant->longitude,
    ]);

    return [$barangay, BarangayReference::distanceKm($tenant->latitude, $tenant->longitude, $latitude, $tenant->longitude)];
}

it('shows the approximate straight-line distance to the home barangay (R3.4/R4.4)', function (): void {
    [$barangay, $expected] = barangayNorthOfTenant('Poblacion', 7.25);
    [$donor] = makeDonor();
    $donor->profile->update(['barangay_id' => $barangay->id]);

    Livewire::test(ListDonors::class)
        ->assertTableColumnStateSet('distance_km', number_format($expected, 2).' km', $donor);
});

it('prefers the consented live barangay over the home barangay for distance (R4.4/R2.4/R2.8)', function (): void {
    [$home] = barangayNorthOfTenant('Home', 99.0);
    [$live, $expected] = barangayNorthOfTenant('Live', 1.5);

    [$donor, $user] = makeDonor();
    $donor->profile->update(['barangay_id' => $home->id]);

    $consent = ConsentedLivetrackingDonorAcc::create(['donor_acc_id' => $user->donorAccount->id]);
    ConsentedDonorLiveBarangayLoc::create([
        'consented_donor_acc_id' => $consent->id,
        'live_barangay_id' => $live->id,
    ]);

    Livewire::test(ListDonors::class)
        ->assertTableColumnStateSet('distance_km', number_format($expected, 2).' km', $donor);
});

it('gives every available donor a distance, with no uncached blank state (R3.4/R4.4)', function (): void {
    [$donor] = makeDonor();

    expect(DonorResource::getEloquentQuery()->whereKey($donor->getKey())->first()->distance_km)
        ->not->toBeNull();
});

it('filters the directory by distance from the viewing facility (R4.4)', function (): void {
    [$near] = barangayNorthOfTenant('Near', 4.0);
    [$middle] = barangayNorthOfTenant('Middle', 8.0);
    [$far] = barangayNorthOfTenant('Far', 30.0);

    [$nearDonor] = makeDonor(['last_name' => 'Near']);
    [$middleDonor] = makeDonor(['last_name' => 'Middle']);
    [$farDonor] = makeDonor(['last_name' => 'Far']);
    $nearDonor->profile->update(['barangay_id' => $near->id]);
    $middleDonor->profile->update(['barangay_id' => $middle->id]);
    $farDonor->profile->update(['barangay_id' => $far->id]);

    Livewire::test(ListDonors::class)
        ->filterTable('distance_km', '5')
        ->assertCanSeeTableRecords([$nearDonor])
        ->assertCanNotSeeTableRecords([$middleDonor, $farDonor])
        ->filterTable('distance_km', '10')
        ->assertCanSeeTableRecords([$nearDonor, $middleDonor])
        ->assertCanNotSeeTableRecords([$farDonor]);
});

it('computes the same distance in SQL as in PHP (R3.4)', function (): void {
    [$barangay, $expected] = barangayNorthOfTenant('Check', 12.5);
    [$donor] = makeDonor();
    $donor->profile->update(['barangay_id' => $barangay->id]);

    $sql = (float) DonorResource::getEloquentQuery()->whereKey($donor->getKey())->first()->distance_km;

    expect($sql)->toEqualWithDelta($expected, 0.001);
});

it('shows the account contact, and a donor record contact only when there is none (R4.4, R4.5)', function (): void {
    [$donor, $user] = makeDonor();
    $donorContact = Contact::create(['contact' => '09171234567', 'kind' => 'PHONE_NUMBER']);
    DonorClaimedContact::create(['contact_id' => $donorContact->id, 'donor_id' => $donor->id]);

    // No account contact: the donor record's claim is what there is, labeled as such.
    expect($donor->fresh()->contactLines())->toBe([
        ['value' => '09171234567', 'kind' => ContactKind::PhoneNumber, 'source' => 'donor record'],
    ]);

    verifyContactFor($user, 'account@example.com');

    // One entry per contact: the value plus the source it came from, with the
    // kind carried alongside for the icon rather than spelled out as a word.
    // With an account contact, the claim made at the desk is not shown beside it.
    expect($donor->fresh()->contactLines())->toBe([
        ['value' => 'account@example.com', 'kind' => ContactKind::Email, 'source' => 'account'],
    ]);

    Livewire::test(ListDonors::class)
        ->assertTableColumnStateSet('contact', [
            ['value' => 'account@example.com', 'kind' => ContactKind::Email, 'source' => 'account'],
        ], $donor);
});

it('lists every contact of the account, and every donor record claim when there is no account contact (R4.4, R4.5)', function (): void {
    [$donor, $user] = makeDonor();
    verifyContactFor($user, 'first@example.com');
    verifyContactFor($user, '+639171111111', 'PHONE_NUMBER');

    foreach (['09171234567', '09181234567'] as $number) {
        $contact = Contact::create(['contact' => $number, 'kind' => 'PHONE_NUMBER']);
        DonorClaimedContact::create(['contact_id' => $contact->id, 'donor_id' => $donor->id]);
    }

    $component = Livewire::test(ListDonors::class)
        ->assertTableColumnStateSet('contact', [
            ['value' => '+639171111111', 'kind' => ContactKind::PhoneNumber, 'source' => 'account'],
            ['value' => 'first@example.com', 'kind' => ContactKind::Email, 'source' => 'account'],
        ], $donor);

    [$walkIn] = makeDonor(['last_name' => 'Claimsonly']);
    $walkIn->user->contacts()->delete();

    foreach (['09191111111', '09192222222'] as $number) {
        $contact = Contact::create(['contact' => $number, 'kind' => 'PHONE_NUMBER']);
        DonorClaimedContact::create(['contact_id' => $contact->id, 'donor_id' => $walkIn->id]);
    }

    expect($walkIn->fresh()->contactLines())->toBe([
        ['value' => '09191111111', 'kind' => ContactKind::PhoneNumber, 'source' => 'donor record'],
        ['value' => '09192222222', 'kind' => ContactKind::PhoneNumber, 'source' => 'donor record'],
    ]);
    // Each contact renders its own kind's icon, so an email never wears the
    // handset and vice versa. Asserted through the column rather than the raw
    // SVG markup, which carries no icon name.
    $column = Livewire::test(ListDonors::class)->instance()->getTable()->getColumn('contact')->record($donor);

    expect($column->getIcon(['kind' => ContactKind::Email]))->toBe(Heroicon::OutlinedEnvelope)
        ->and($column->getIcon(['kind' => ContactKind::PhoneNumber]))->toBe(Heroicon::OutlinedPhone)
        // The kind's own colour comes along, so the icons stay distinguishable.
        ->and($column->getIconColor(['kind' => ContactKind::Email]))->toBe(ContactKind::Email->getColor());
});

it('does not run a query per donor row when rendering the directory (R4.4)', function (): void {
    $renderQueryCount = function (): array {
        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::test(ListDonors::class)->assertOk();

        $log = DB::getQueryLog();

        DB::disableQueryLog();

        return array_map(fn (array $entry): string => $entry['query'], $log);
    };

    // Render once to warm the guards and tenant: those resolve once per request
    // and would otherwise look like per-render cost.
    $renderQueryCount();

    // Render twice on the same page so the comparison is like for like: the
    // second render adds a donor, and must not add a query.
    makeDonor(['last_name' => 'Counted']);

    $before = $renderQueryCount();

    makeDonor(['last_name' => 'Counted']);

    $after = $renderQueryCount();

    // The contact and account columns read user, contacts and claims for every
    // row, so a regressed eager load makes a bigger page strictly more
    // expensive. Adding a donor must add no queries at all.
    expect(count($after))->toBe(count($before));
});

it('describes a temporary deferral with its end date, lapsed or not (R4.4)', function (): void {
    [$temporary] = makeDonor();
    [$lapsed] = makeDonor();
    [$indefinite] = makeDonor();

    donorDeferredAt($temporary, $this->tenant, DeferralSeverity::Temporary, now()->addWeek());
    donorDeferredAt($lapsed, $this->tenant, DeferralSeverity::Temporary, now()->addWeek())->update(['deferred_until' => now()->subDay()]);
    donorDeferredAt($indefinite, $this->tenant, DeferralSeverity::Indefinite);

    $column = Livewire::test(ListDonors::class)->instance()->getTable()->getColumn('deferral_status');
    $row = fn (Donor $donor): Donor => DonorResource::getEloquentQuery()->whereKey($donor->getKey())->first();

    // A lapsed TEMPORARY deferral no longer blocks, so it must not read as if
    // it still does.
    expect($column->record($row($temporary))->getDescriptionBelow())->toStartWith('Until ')
        ->and($column->record($row($lapsed))->getDescriptionBelow())->toStartWith('Deferral lapsed ')
        // INDEFINITE/PERMANENT never expire, so they carry no date to show.
        ->and($column->record($row($indefinite))->getDescriptionBelow())->toBeNull();
});

it('binds the viewing facility position as parameters instead of inlining it (R4.4)', function (): void {
    $query = DonorResource::getEloquentQuery();

    // The facility's coordinates feed a haversine expression, so they must be
    // bound parameters, never interpolated SQL.
    expect($query->toSql())
        ->toContain('distance_barangay')
        ->not->toContain((string) $this->tenant->latitude)
        ->and($query->getBindings())->toContain((float) $this->tenant->latitude);
});

it('resolves the scanned donor on the view page (R8.1)', function (): void {
    // The directory query's joins all carry an `id`, so record binding has to
    // stay off them: Filament binds by an unqualified key.
    [$donor] = makeDonor();

    Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])
        ->assertOk()
        ->assertSee('JUAN DELA CRUZ');
});

it('offers no donor account or donation actions on the directory (R4.4)', function (): void {
    [$donor] = makeDonor();

    $actions = Livewire::test(ListDonors::class)
        ->instance()
        ->getTable()
        ->getRecordActions();

    expect($actions)->toBeEmpty();
});

it('opens with Currently available switched on, hiding donors who are not available (R4.4)', function (): void {
    [$available] = makeDonor(['last_name' => 'Free']);
    [$deferred] = makeDonor(['last_name' => 'Deferred']);
    [$donating] = makeDonor(['last_name' => 'Busy']);

    $deferred->update(['deferral_status' => DeferralSeverity::Indefinite, 'deferred_until' => null]);
    DonationAttempt::factory()->create(['donor_id' => $donating->id, 'status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);

    $page = Livewire::test(ListDonors::class)
        ->assertCanSeeTableRecords([$available])
        ->assertCanNotSeeTableRecords([$deferred, $donating]);

    // Switched off, everyone is there.
    $page->removeTableFilter('currently_available')
        ->assertCanSeeTableRecords([$available, $deferred, $donating]);
});

it('works out no distance for a donor who is currently donating or deferred, and leaves them out of a distance filter (R3.4/R4.4)', function (): void {
    [$near] = barangayNorthOfTenant('Close', 2.0);

    [$available] = makeDonor(['last_name' => 'Avail']);
    [$donating] = makeDonor(['last_name' => 'Donating']);
    [$temporary] = makeDonor(['last_name' => 'Temp']);
    [$permanent] = makeDonor(['last_name' => 'Perm']);

    foreach ([$available, $donating, $temporary, $permanent] as $donor) {
        $donor->profile->update(['barangay_id' => $near->id]);
    }

    DonationAttempt::factory()->create(['donor_id' => $donating->id, 'status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);
    $temporary->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => now()->addWeek()]);
    $permanent->update(['deferral_status' => DeferralSeverity::Permanent, 'deferred_until' => null]);

    $distance = fn (Donor $donor) => DonorResource::getEloquentQuery()->whereKey($donor->getKey())->first()->distance_km;

    expect($distance($available))->not->toBeNull()
        ->and($distance($donating))->toBeNull()
        ->and($distance($temporary))->toBeNull()
        ->and($distance($permanent))->toBeNull();

    // They show a dash, and a distance filter (with the availability filter off) finds only the available donor.
    Livewire::test(ListDonors::class)
        ->removeTableFilter('currently_available')
        ->assertTableColumnStateSet('distance_km', null, $donating)
        ->filterTable('distance_km', '5')
        ->assertCanSeeTableRecords([$available])
        ->assertCanNotSeeTableRecords([$donating, $temporary, $permanent]);
});

it('orders available donors by distance first, then donors with a date they may give again, then those with none (R4.4, B75)', function (): void {
    [$near] = barangayNorthOfTenant('Near', 2.0);
    [$far] = barangayNorthOfTenant('Far', 9.0);

    // Names run against the expected order, so it is the availability that decides, not the name.
    [$permanent] = makeDonor(['last_name' => 'Aaa']);
    [$temporary] = makeDonor(['last_name' => 'Bbb']);
    [$donating] = makeDonor(['last_name' => 'Ccc']);
    [$available] = makeDonor(['last_name' => 'Ddd']);
    [$farAvailable] = makeDonor(['last_name' => 'Eee']);

    foreach ([$permanent, $temporary, $donating, $available] as $donor) {
        $donor->profile->update(['barangay_id' => $near->id]);
    }

    $farAvailable->profile->update(['barangay_id' => $far->id]);

    $permanent->update(['deferral_status' => DeferralSeverity::Permanent, 'deferred_until' => null]);
    $temporary->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => now()->addWeek()]);
    DonationAttempt::factory()->create(['donor_id' => $donating->id, 'status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);

    // With the filter off, so the order applies to everyone; the default sort is the one in force. The
    // temporary deferral has a date, so it comes before the permanent one and the donor mid-donation,
    // who have none and tie by name (Aaa before Ccc).
    Livewire::test(ListDonors::class)
        ->removeTableFilter('currently_available')
        ->assertCanSeeTableRecords([$available, $farAvailable, $temporary, $permanent, $donating], inOrder: true);

    // Sorting the distance column either way keeps the available donors first, the rest after them in the same order.
    Livewire::test(ListDonors::class)
        ->removeTableFilter('currently_available')
        ->sortTable('distance_km')
        ->assertCanSeeTableRecords([$available, $farAvailable, $temporary, $permanent, $donating], inOrder: true)
        ->sortTable('distance_km', 'desc')
        ->assertCanSeeTableRecords([$farAvailable, $available, $temporary, $permanent, $donating], inOrder: true);
});

it('reads Recently donated for a donor inside the donation interval, in the same group as a temporary deferral (R4.4, R6.3)', function (): void {
    [$recent] = makeDonor(['last_name' => 'Recent']);
    [$cleared] = makeDonor(['last_name' => 'Cleared']);
    [$donating] = makeDonor(['last_name' => 'Donating']);
    [$temporary] = makeDonor(['last_name' => 'Temporary']);
    [$available] = makeDonor(['last_name' => 'Zavailable']);
    [$near] = barangayNorthOfTenant('Close', 2.0);

    foreach ([$recent, $cleared, $donating, $temporary, $available] as $donor) {
        $donor->profile->update(['barangay_id' => $near->id]);
    }

    donorAttempt($recent, now()->subDays(10));
    donorAttempt($cleared, now()->subDays(100));
    DonationAttempt::factory()->create(['donor_id' => $donating->id, 'status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);
    $temporary->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => now()->addWeek()]);

    Livewire::test(ListDonors::class)
        ->removeTableFilter('currently_available')
        ->assertTableColumnStateSet('deferral_status', 'Recently donated', $recent)
        ->assertTableColumnStateSet('deferral_status', 'Available', $cleared)
        ->assertTableColumnStateSet('distance_km', null, $recent)
        // After the available ones, in one group with the temporary deferral, and before the donor
        // mid-donation, who has no date. (A temporary deferral ends sooner than the interval of this
        // recent donor, so it comes first.)
        ->assertCanSeeTableRecords([$cleared, $available, $temporary, $recent, $donating], inOrder: true);

    // And they are not "Currently available".
    Livewire::test(ListDonors::class)->assertCanNotSeeTableRecords([$recent]);
});

it('sees an attempt in progress at another facility even with the panel scoping attempts to this one (R4.1, R4.4)', function (): void {
    // In a real panel request Filament limits every DonationAttempt query to the current facility.
    // Eligibility and the directory are network-wide, so they must look past that.

    [$donor] = makeDonor(['last_name' => 'Elsewhere']);
    [$donatedElsewhere] = makeDonor(['last_name' => 'Gaveelsewhere']);
    $other = donorTenant('Other Bank', BsfKind::BloodBank);

    DonationAttempt::factory()->create(['donor_id' => $donor->id, 'blood_bank_id' => $other->id, 'status' => DonationAttemptStatus::WaitingExamination, 'ended_at' => null]);
    DonationAttempt::factory()->create(['donor_id' => $donatedElsewhere->id, 'blood_bank_id' => $other->id, 'status' => DonationAttemptStatus::Donated, 'started_at' => now()->subDays(5), 'ended_at' => now()->subDays(5)]);

    // The scoping is really on: this facility's own attempts query does not see the other one.
    expect(DonationAttempt::query()->where('donor_id', $donor->id)->count())->toBe(0);

    // The donor's own rule is network-wide.
    expect($donor->eligibility()['open_attempt'])->not->toBeNull()
        ->and($donor->eligibility()['eligible'])->toBeFalse()
        ->and($donatedElsewhere->eligibility()['eligible'])->toBeFalse()
        ->and(Donor::query()->eligibleForAttempt()->pluck('donors.id')->all())->not->toContain($donor->id, $donatedElsewhere->id);

    // So is the directory: not available, no distance, and the badge says only that (B75), without naming the facility.
    Livewire::test(ListDonors::class)->assertCanNotSeeTableRecords([$donor, $donatedElsewhere]);

    Livewire::test(ListDonors::class)
        ->removeTableFilter('currently_available')
        ->assertTableColumnStateSet('deferral_status', DonorAvailability::NOT_AVAILABLE, $donor)
        ->assertTableColumnStateSet('deferral_status', 'Recently donated', $donatedElsewhere)
        ->assertTableColumnStateSet('distance_km', null, $donor)
        // The badge and the order agree: recently donated has a date, so it comes before not available.
        ->assertCanSeeTableRecords([$donatedElsewhere, $donor], inOrder: true);
});

it('does not name the facility holding a donor\'s attempt, nor link to it, on the donor page (R4.1, R7.4)', function (): void {

    [$donor] = makeDonor(['last_name' => 'Elsewhere']);
    $other = donorTenant('Hidden Other Bank', BsfKind::BloodBank);
    $attempt = DonationAttempt::factory()->create(['donor_id' => $donor->id, 'blood_bank_id' => $other->id, 'status' => DonationAttemptStatus::WaitingExamination, 'ended_at' => null]);

    Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])
        ->assertSee(DonorAvailability::NOT_AVAILABLE)
        ->assertDontSee('At another facility')
        ->assertDontSee('Hidden Other Bank')
        ->assertDontSee(DonationAttemptResource::getUrl('view', ['record' => $attempt]));
});

/** A donor with an attempt in progress at another facility, with the panel scoping attempts to this one. */
function donorDonatingElsewhere(string $lastName = 'Elsewhere'): array
{

    [$donor, $user, $profile] = makeDonor(['last_name' => $lastName]);
    $other = donorTenant('Hidden Other Bank', BsfKind::BloodBank);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id, 'blood_bank_id' => $other->id,
        'status' => DonationAttemptStatus::WaitingExamination, 'ended_at' => null,
    ]);

    return [$donor, $attempt, $profile, $user];
}

it('does not let this facility start a second attempt for a donor who is donating elsewhere (R4.1)', function (): void {
    [$donor] = donorDonatingElsewhere();

    expect(fn () => app(StartDonationAttemptAction::class)->handle($donor, $this->tenant, $this->staff->bsfStaffAccount))
        ->toThrow(ValidationException::class, 'not available for a donation attempt');
});

it('searches a donor who is donating elsewhere as not available, without saying why (R4.1, B75)', function (): void {
    [, , $profile] = donorDonatingElsewhere();

    expect(app(SearchProfilesForDonationAction::class)->matchProfile($profile)->blocker)->toBe(DonationSearchBlocker::NotAvailable);
});

it('keeps another facility\'s attempt out of this facility\'s attempts list, policy and page (R4.1, R7.4)', function (): void {
    [, $attempt] = donorDonatingElsewhere();

    // Not in the list, and the policy refuses it.
    Livewire::test(ListDonationAttempts::class)->assertCanNotSeeTableRecords([$attempt]);
    expect($this->staff->can('view', $attempt))->toBeFalse()
        ->and($this->staff->can('update', $attempt))->toBeFalse()
        ->and($this->staff->can('recordStage', $attempt))->toBeFalse();

    // Its own page does not open for this facility's staff.
    Livewire::test(ViewDonationAttempt::class, ['record' => $attempt->getKey()])->assertNotFound();

});

it('counts a partner facility\'s attempt as a link on the drive, whoever is looking (R5.3)', function (): void {

    $partner = donorTenant('Partner Bank', BsfKind::BloodBank);
    $drive = BloodDrive::factory()->create(['headed_by_verified_bsf' => $this->tenant->id]);
    [$donor] = makeDonor(['last_name' => 'Atdrive']);

    DonationAttempt::factory()->create(['donor_id' => $donor->id, 'blood_bank_id' => $partner->id, 'from_blood_drive_id' => $drive->id, 'status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);

    // The host's schedule and venue are frozen by the partner's attempt too.
    expect($drive->hasLinks())->toBeTrue();
});

it('puts a known blood type before an unknown one among available donors at the same distance, then by first name (R4.4)', function (): void {
    [$near] = barangayNorthOfTenant('Close', 2.0);
    [$far] = barangayNorthOfTenant('Farther', 6.0);

    // First names run alphabetically within each kind; last names run against them.
    [$unknownA] = makeDonor(['first_name' => 'Abe', 'last_name' => 'Zulu']);
    [$knownB] = makeDonor(['first_name' => 'Bea', 'last_name' => 'Yu']);
    [$knownC] = makeDonor(['first_name' => 'Cal', 'last_name' => 'Xu']);
    [$unknownD] = makeDonor(['first_name' => 'Dee', 'last_name' => 'Aaron']);
    [$nearUnknown] = makeDonor(['first_name' => 'Zed', 'last_name' => 'Aaa']);

    foreach ([$unknownA, $knownB, $knownC, $unknownD] as $donor) {
        $donor->profile->update(['barangay_id' => $far->id]);
    }

    $nearUnknown->profile->update(['barangay_id' => $near->id]);

    foreach ([$unknownA, $unknownD, $nearUnknown] as $donor) {
        $donor->update(['blood_type' => null, 'rh_factor' => null]);
    }

    // Distance first (even with no blood type), then known before unknown, then alphabetical.
    Livewire::test(ListDonors::class)
        ->assertCanSeeTableRecords([$nearUnknown, $knownB, $knownC, $unknownA, $unknownD], inOrder: true);
});

it('orders temporary deferrals and recent donors as one group, soonest eligible first, then those with no date by name (R4.4, B75)', function (): void {
    [$tempSoon] = makeDonor(['last_name' => 'Zsoon']);
    [$recentSoon] = makeDonor(['last_name' => 'Ymid']);
    [$tempLater] = makeDonor(['last_name' => 'Xlater']);
    [$recentLater] = makeDonor(['last_name' => 'Wlatest']);
    [$indefinite] = makeDonor(['last_name' => 'Vindef']);
    [$permanent] = makeDonor(['last_name' => 'Apermanent']);

    $tempSoon->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => now()->addDays(5)]);
    $tempLater->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => now()->addDays(30)]);
    donorAttempt($recentSoon, now()->subDays(70));   // may give again in 20 days
    donorAttempt($recentLater, now()->subDays(10));  // in 80 days
    $indefinite->update(['deferral_status' => DeferralSeverity::Indefinite, 'deferred_until' => null]);
    $permanent->update(['deferral_status' => DeferralSeverity::Permanent, 'deferred_until' => null]);

    foreach ([true, false] as $descending) {
        $page = Livewire::test(ListDonors::class)->removeTableFilter('currently_available');

        if ($descending) {
            $page->sortTable('distance_km', 'desc');
        }

        // Names run against the dated group, so eligibility decides it. The two with no date tie, and the
        // name decides: how long the deferral lasts is not an order any bank is told (B75).
        $page->assertCanSeeTableRecords([$tempSoon, $recentSoon, $tempLater, $recentLater, $permanent, $indefinite], inOrder: true);
    }
});

it('keeps donors with no blood type when a blood type is chosen in the filter (R4.4)', function (): void {
    [$match] = makeDonor(['last_name' => 'Match']);
    [$other] = makeDonor(['last_name' => 'Other']);
    [$unknown] = makeDonor(['last_name' => 'Unknown']);
    [$typeOnly] = makeDonor(['last_name' => 'Typeonly']);

    $other->update(['blood_type' => 'A', 'rh_factor' => 'NEGATIVE']);
    $unknown->update(['blood_type' => null, 'rh_factor' => null]);
    $typeOnly->update(['blood_type' => 'O', 'rh_factor' => null]);

    Livewire::test(ListDonors::class)
        ->filterTable('blood_group', 'O+')
        ->assertCanSeeTableRecords([$match, $unknown, $typeOnly])
        ->assertCanNotSeeTableRecords([$other]);
});

it('puts currently donating donors without a blood type last in their group (R4.4)', function (): void {
    [$unknownFirst] = makeDonor(['first_name' => 'Abe', 'last_name' => 'Unknown']);
    [$knownLater] = makeDonor(['first_name' => 'Zed', 'last_name' => 'Known']);
    $unknownFirst->update(['blood_type' => null, 'rh_factor' => null]);

    foreach ([$unknownFirst, $knownLater] as $donor) {
        DonationAttempt::factory()->create(['donor_id' => $donor->id, 'status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);
    }

    Livewire::test(ListDonors::class)
        ->removeTableFilter('currently_available')
        ->assertCanSeeTableRecords([$knownLater, $unknownFirst], inOrder: true);
});

it('blocks a donor from their own page and returns staff to the directory, which no longer lists them (R2.2, R4.4)', function (): void {
    [$donor, , $profile] = makeDonor(['last_name' => 'Withdrawn']);

    $page = Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])
        ->callAction('blockProfile');

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Blocked);

    $page->assertRedirect(DonorResource::getUrl('index'));

    Livewire::test(ListDonors::class)
        ->removeTableFilter('currently_available')
        ->assertCanNotSeeTableRecords([$donor]);
});

it('presents donor identity before availability, personal details and account contacts', function (): void {
    [$donor, $user] = makeDonor(['first_name' => 'Maria', 'last_name' => '<script>donorName</script>']);
    verifyContactFor($user, 'maria@example.com');
    $this->actingAs($this->staff, 'facility');

    Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])
        ->assertSeeHtmlInOrder([
            'aria-label="Donor summary"',
            e($donor->profile->full_name),
            'Blood type',
            'O+',
            'Availability',
            'Last donation',
            '</aside>',
            'Details',
            'Contacts',
            'Personal details',
            'Birthdate',
            'User contacts',
            'maria@example.com',
        ])
        ->assertDontSeeHtml('<SCRIPT>DONORNAME</SCRIPT>')
        ->assertSchemaComponentHidden('donorContacts', schema: 'infolist');
});

it('shows missing blood type and donor contacts for a donor without an account', function (): void {
    $donor = Donor::factory()->create([
        'profile_id' => donorProfile()->id,
        'blood_type' => null,
        'rh_factor' => null,
    ]);
    $this->actingAs($this->staff, 'facility');

    Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])
        ->assertSee('Not recorded')
        ->assertSee('Donor contacts')
        ->assertSchemaComponentHidden('userContacts', schema: 'infolist');
});

it('offers the user page for a donor with an account and Register account instead for one with none (R1.16, R1.18)', function (): void {
    [$withAccount, , $accountProfile] = makeDonor(['last_name' => 'Hasaccount']);
    $walkIn = Donor::factory()->create(['profile_id' => donorProfile(['last_name' => 'Walkin'])->id]);

    Livewire::test(ViewDonor::class, ['record' => $withAccount->getKey()])
        ->assertActionHidden('registerAccount')
        ->assertActionVisible('userPage')
        ->assertActionHasUrl('userPage', FacilityAccountResource::getUrl('view', ['record' => $accountProfile]))
        ->assertActionVisible('startAttempt');
    Livewire::test(ViewDonor::class, ['record' => $walkIn->getKey()])
        ->assertActionVisible('registerAccount')
        ->assertActionHidden('userPage')
        ->assertActionVisible('startAttempt');
});

it('keeps the account\'s contacts and the donor\'s own claims apart, so a claim is never hidden by an account contact (R4.5)', function (): void {
    [$donor, $user] = makeDonor(['last_name' => 'Both']);
    verifyContactFor($user, 'account@example.com');

    $claim = Contact::create(['contact' => '09171234567', 'kind' => 'PHONE_NUMBER']);
    DonorClaimedContact::create(['contact_id' => $claim->id, 'donor_id' => $donor->id]);

    $donor = $donor->fresh();

    expect($donor->accountContacts()->pluck('contact')->all())->toBe(['account@example.com'])
        ->and($donor->claimedDonorContacts()->pluck('contact')->all())->toBe(['09171234567']);
});

it('keeps a blocked donor\'s page from staff and gives the administrators who may lift the block the unblock alone (R2.2)', function (): void {
    [$donor, , $profile] = makeDonor(['last_name' => 'Withdrawn']);
    $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value])->save();

    $staff = User::factory()->create(['profile_id' => donorProfile(['last_name' => 'Plainstaff'])->id, 'password' => bcrypt('password'), 'status' => 'VERIFIED']);
    donorStaffAccount($staff, $this->tenant, BsfStaffRole::Staff->value);

    // Staff cannot open it; the administrator can, to identify the donor and unblock.
    expect($staff->can('view', $donor->fresh()))->toBeFalse()
        ->and($this->staff->can('view', $donor->fresh()))->toBeTrue();

    Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])
        ->assertActionHidden('startAttempt')
        ->assertActionHidden('editProfile')
        ->assertActionHidden('blockProfile')
        ->callAction('unblockProfile');

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Active);
});

it('opens a donor\'s page in every availability state (R4.4)', function (): void {
    [$available] = makeDonor(['last_name' => 'Free']);
    [$donating] = makeDonor(['last_name' => 'Busy']);
    [$recent] = makeDonor(['last_name' => 'Recent']);
    [$deferred] = makeDonor(['last_name' => 'Deferred']);
    $walkIn = Donor::factory()->create(['profile_id' => donorProfile(['last_name' => 'Walkin'])->id, 'blood_type' => null, 'rh_factor' => null]);

    DonationAttempt::factory()->create(['donor_id' => $donating->id, 'status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);
    donorAttempt($recent, now()->subDays(10));
    $deferred->update(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => now()->addWeek()]);

    foreach ([$available, $donating, $recent, $deferred, $walkIn] as $donor) {
        Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])->assertSuccessful();
    }
});

it('lists only donors with no user account on the No account page, and not for a blood station (R4.4)', function (): void {
    [$withAccount] = makeDonor(['last_name' => 'Hasaccount']);
    $walkIn = Donor::factory()->create(['profile_id' => donorProfile(['last_name' => 'Walkin'])->id]);

    Livewire::test(ListNoAccountDonors::class)
        ->assertCanSeeTableRecords([$walkIn])
        ->assertCanNotSeeTableRecords([$withAccount]);

    $station = donorTenant('Ormoc Blood Station', BsfKind::BloodStation);
    $stationUser = User::factory()->create(['profile_id' => donorProfile(['last_name' => 'Station'])->id, 'password' => bcrypt('password')]);
    donorStaffAccount($stationUser, $station, BsfStaffRole::Administrator->value);
    donorLogIn($stationUser, $station);

    expect(NoAccountDonorResource::canViewAny())->toBeFalse();
});

it('lists blocked donors on the Blocked page for a blood bank administrator only (R2.2)', function (): void {
    [$blocked, , $blockedProfile] = makeDonor(['last_name' => 'Withdrawn']);
    [$active] = makeDonor(['last_name' => 'Active']);
    $blockedProfile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value, 'block_requested_at' => now()])->save();

    // The administrator who is signed in finds the blocked donor, and not the active one.
    Livewire::test(ListBlockedDonors::class)
        ->assertCanSeeTableRecords([$blocked])
        ->assertCanNotSeeTableRecords([$active]);

    expect(BlockedDonorResource::canViewAny())->toBeTrue();

    // Plain staff of the same bank, and a blood station administrator, are not offered it.
    $staff = User::factory()->create(['profile_id' => donorProfile(['last_name' => 'Plainstaff'])->id, 'password' => bcrypt('password'), 'status' => 'VERIFIED']);
    donorStaffAccount($staff, $this->tenant, BsfStaffRole::Staff->value);
    donorLogIn($staff, $this->tenant);
    expect(BlockedDonorResource::canViewAny())->toBeFalse();

    $station = donorTenant('Ormoc Blood Station', BsfKind::BloodStation);
    $stationAdmin = User::factory()->create(['profile_id' => donorProfile(['last_name' => 'Stationadmin'])->id, 'password' => bcrypt('password'), 'status' => 'VERIFIED']);
    donorStaffAccount($stationAdmin, $station, BsfStaffRole::Administrator->value);
    donorLogIn($stationAdmin, $station);
    expect(BlockedDonorResource::canViewAny())->toBeFalse();
});

it('shows a blocked donor with an account in both blocked lists, and the others in only the one that is theirs (R2.2, B26)', function (): void {
    $block = fn (Profile $profile) => $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value, 'block_requested_at' => now()])->save();

    [$withAccount, , $withAccountProfile] = makeDonor(['last_name' => 'Withaccount']);
    $noAccountProfile = donorProfile(['last_name' => 'Noaccount']);
    $noAccount = Donor::factory()->create(['profile_id' => $noAccountProfile->id]);
    $staffProfile = donorProfile(['last_name' => 'Staffonly']);
    donorStaffAccount(User::factory()->create(['profile_id' => $staffProfile->id, 'password' => bcrypt('password'), 'status' => 'VERIFIED']), $this->tenant, BsfStaffRole::Staff->value);

    foreach ([$withAccountProfile, $noAccountProfile, $staffProfile] as $profile) {
        $block($profile);
    }

    // Donors > Blocked: donors only, with or without an account.
    Livewire::test(ListBlockedDonors::class)
        ->assertCanSeeTableRecords([$withAccount, $noAccount])
        ->assertCountTableRecords(2);

    // Users > Blocked: people with an account, the bank's own staff and any donor.
    Livewire::withQueryParams(['tab' => 'blocked'])->test(ListFacilityAccounts::class)
        ->assertCanSeeTableRecords([$withAccountProfile, $staffProfile])
        ->assertCanNotSeeTableRecords([$noAccountProfile]);
});

it('unblocks a donor from the Blocked page (R2.2, R2.3)', function (): void {
    [$blocked, , $profile] = makeDonor(['last_name' => 'Consenting']);
    $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value, 'block_requested_at' => now()])->save();

    Livewire::test(ListBlockedDonors::class)->callTableAction('unblockProfile', $blocked);

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Active);
});

it('does not let a bank administrator block a person who is donating at another blood bank, but lets them once it has ended or when it is their own (R2.2)', function (): void {

    [$donor, , $profile] = makeDonor(['last_name' => 'Midattempt']);
    $other = donorTenant('Other Bank', BsfKind::BloodBank);
    $attempt = DonationAttempt::factory()->create(['donor_id' => $donor->id, 'blood_bank_id' => $other->id, 'status' => DonationAttemptStatus::WaitingExamination, 'ended_at' => null]);

    $block = fn () => app(BlockProfileAction::class)->handle($profile->fresh(), $this->staff, 'BLOOD_BANK_ADMINISTRATOR');

    expect($block)->toThrow(ValidationException::class, 'donating at another blood bank');
    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Active);

    // Once that attempt has ended, the block goes through.
    $attempt->update(['status' => DonationAttemptStatus::DonorCancelled, 'ended_at' => now()]);
    $block();

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Blocked);

    // An attempt at the administrator's own bank does not stop the block.
    [$ownDonor, , $ownProfile] = makeDonor(['last_name' => 'Ownattempt']);
    DonationAttempt::factory()->create(['donor_id' => $ownDonor->id, 'blood_bank_id' => $this->tenant->id, 'status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);
    app(BlockProfileAction::class)->handle($ownProfile->fresh(), $this->staff, 'BLOOD_BANK_ADMINISTRATOR');

    expect($ownProfile->fresh()->block_status)->toBe(ProfileBlockStatus::Blocked);
});

it('ends a blocked person\'s open attempt as cancelled by the donor, with a system entry, and keeps completed donations (R2.2)', function (): void {
    [$donor, , $profile] = makeDonor(['last_name' => 'Withdrawing']);
    $open = DonationAttempt::factory()->create(['donor_id' => $donor->id, 'blood_bank_id' => $this->tenant->id, 'status' => DonationAttemptStatus::WaitingExamination, 'ended_at' => null]);
    $done = donorAttempt($donor, now()->subDays(200));

    app(BlockProfileAction::class)->handle($profile->fresh(), $this->staff, 'BLOOD_BANK_ADMINISTRATOR');

    $entry = $open->timeline()->where('action', DonationAction::DonorCancelled)->sole();

    expect($open->fresh()->status)->toBe(DonationAttemptStatus::DonorCancelled)
        ->and($open->fresh()->ended_at)->not->toBeNull()
        ->and($open->fresh()->outcome_notes)->toBe('The donor\'s profile was blocked.')
        ->and($entry->recorded_by)->toBeNull()
        ->and($done->fresh()->status)->toBe(DonationAttemptStatus::Donated);
});

it('keeps a blocked donor\'s attempts from the Donations list and from staff, and read-only for an administrator (R2.2)', function (): void {
    [$donor, , $profile] = makeDonor(['last_name' => 'Withdrawn']);
    $attempt = donorAttempt($donor, now()->subDays(200));
    [$other, , $otherProfile] = makeDonor(['last_name' => 'Stillactive']);
    $otherAttempt = donorAttempt($other, now()->subDays(200));

    $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value])->save();

    $staff = User::factory()->create(['profile_id' => donorProfile(['last_name' => 'Plainstaff'])->id, 'password' => bcrypt('password'), 'status' => 'VERIFIED']);
    donorStaffAccount($staff, $this->tenant, BsfStaffRole::Staff->value);

    // The list opens on attempts in progress; ask for all of them, so ended ones count too.
    Livewire::test(ListDonationAttempts::class)
        ->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$otherAttempt])
        ->assertCanNotSeeTableRecords([$attempt]);

    expect($staff->can('view', $attempt->fresh()))->toBeFalse()
        ->and($this->staff->can('view', $attempt->fresh()))->toBeTrue()
        ->and($this->staff->can('update', $attempt->fresh()))->toBeFalse()
        ->and($this->staff->can('view', $otherAttempt->fresh()))->toBeTrue();
});

it('gives a donor with an account the user contacts and their actions, and one without only the donor contacts (R4.4, R1.18, R4.5)', function (): void {
    [$donor, $user] = makeDonor(['last_name' => 'Hasaccount']);
    $verified = verifyContactFor($user, 'first@example.com');
    $walkIn = Donor::factory()->create(['profile_id' => donorProfile(['last_name' => 'Walkin'])->id]);
    $contacts = fn (string $name): TestAction => TestAction::make($name)->schemaComponent('userContacts', schema: 'infolist');

    Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])
        ->assertActionVisible($contacts('addContact'))
        // Revoking a contact is an app administrator's, so a facility actor is never offered it.
        ->assertDontSee('Revoke')
        ->callAction($contacts('addContact'), ['new_contact' => 'second@example.com'])
        ->assertHasNoActionErrors();

    expect($user->contacts()->pluck('contact')->all())->toContain('second@example.com');

    $unverified = $user->contacts()->where('contact', 'second@example.com')->firstOrFail();
    $rowAction = fn (string $name, Contact $contact): TestAction => TestAction::make($name)
        ->schemaComponent('userContacts.accountContactRows.'.$contact->id.'.contactActions', schema: 'infolist');

    Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])
        ->assertSeeHtml('data-contact-row')
        ->assertDontSee(' · Verified')
        ->assertActionDoesNotExist($contacts('verifyContact'))
        ->assertActionDisabledWithReason($rowAction('replaceContact', $verified))
        ->assertActionEnabled($rowAction('verifyContact', $unverified))
        ->assertActionHidden($rowAction('revokeContact', $unverified))
        ->mountAction($rowAction('replaceContact', $unverified))
        ->assertSchemaComponentDoesNotExist('contact_id', 'mountedActionSchema0')
        ->setActionData(['contact_id' => $verified->id, 'new_contact' => 'row-updated@example.com'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($verified->fresh()->claiming_user_id)->toBe($user->id);
    expect($unverified->fresh()->claiming_user_id)->toBeNull();
    expect($user->contacts()->pluck('contact')->all())->toContain('row-updated@example.com');

    Livewire::test(ViewDonor::class, ['record' => $walkIn->getKey()])
        ->assertSchemaComponentHidden('userContacts', schema: 'infolist');
});

it('lets a bank administrator add and remove a no-account donor\'s contacts, one email and one phone at most, and no one else (R4.5)', function (): void {
    $walkIn = Donor::factory()->create(['profile_id' => donorProfile(['last_name' => 'Walkin'])->id]);
    $manage = app(ManageDonorContactsAction::class);

    $manage->add($walkIn, ['phone' => '09171234567', 'email' => 'walkin@example.com'], $this->staff);

    expect($walkIn->claimedDonorContacts()->pluck('contact')->all())->toEqualCanonicalizing(['+639171234567', 'walkin@example.com'])
        // A kind the donor holds cannot be added again: the old one goes first.
        ->and(fn () => $manage->add($walkIn, ['phone' => '09189999999'], $this->staff))->toThrow(ValidationException::class, 'already has a phone number');

    $phone = $walkIn->claimedDonorContacts()->firstWhere('kind', ContactKind::PhoneNumber);
    $manage->remove($walkIn, $phone, $this->staff);

    expect($walkIn->fresh()->claimedDonorContacts()->pluck('contact')->all())->toBe(['walkin@example.com'])
        ->and(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'DONOR_CONTACT_UNCLAIMED'))->sole()->actor_id)->toBe($this->staff->id);

    // Plain staff, and a donor who has an account, are refused.
    $staff = User::factory()->create(['profile_id' => donorProfile(['last_name' => 'Plainstaff'])->id, 'password' => bcrypt('password'), 'status' => 'VERIFIED']);
    donorStaffAccount($staff, $this->tenant, BsfStaffRole::Staff->value);
    [$withAccount] = makeDonor(['last_name' => 'Hasaccount']);

    expect(fn () => $manage->add($walkIn, ['phone' => '09189999999'], $staff))->toThrow(AuthorizationException::class)
        ->and(fn () => $manage->add($withAccount, ['phone' => '09189999999'], $this->staff))->toThrow(ValidationException::class, 'has an account');
});

it('offers Add contact and Remove contact on the donor contacts of a donor with no account (R4.5)', function (): void {
    $walkIn = Donor::factory()->create(['profile_id' => donorProfile(['last_name' => 'Walkin'])->id]);
    $contacts = fn (string $name): TestAction => TestAction::make($name)->schemaComponent('donorContacts', schema: 'infolist');

    Livewire::test(ViewDonor::class, ['record' => $walkIn->getKey()])
        ->assertActionVisible($contacts('addDonorContact'))
        ->callAction($contacts('addDonorContact'), ['phone' => '09171234567'])
        ->assertHasNoActionErrors();

    expect($walkIn->claimedDonorContacts()->pluck('contact')->all())->toBe(['+639171234567']);
});

it('disables Add contact once both kinds are held and removes only the contact selected by its row (R4.5, B92)', function (): void {
    $walkIn = Donor::factory()->create(['profile_id' => donorProfile(['last_name' => 'Twokinds'])->id]);
    $contacts = fn (string $name): TestAction => TestAction::make($name)->schemaComponent('donorContacts', schema: 'infolist');

    Livewire::test(ViewDonor::class, ['record' => $walkIn->getKey()])
        ->assertActionEnabled($contacts('addDonorContact'))
        ->assertActionDoesNotExist($contacts('removeDonorContact'));

    app(ManageDonorContactsAction::class)->add($walkIn, ['phone' => '09171234567', 'email' => 'both@example.com'], $this->staff);

    $phone = $walkIn->claimedDonorContacts()->firstWhere('kind', ContactKind::PhoneNumber);
    $remove = TestAction::make('removeDonorContact')
        ->schemaComponent('donorContacts.donorContactRows.'.$phone->id.'.contactActions', schema: 'infolist');

    Livewire::test(ViewDonor::class, ['record' => $walkIn->getKey()])
        ->assertSeeHtml('data-contact-row')
        ->assertSee('Unverified')
        ->assertDontSee(' · Not verified')
        ->assertActionDisabledWithReason($contacts('addDonorContact'))
        ->assertActionEnabled($remove)
        ->callAction($remove)
        ->assertHasNoActionErrors();

    expect($walkIn->fresh()->claimedDonorContacts()->pluck('contact')->all())->toBe(['both@example.com']);
});

it('lists the donor\'s attempts at this blood bank on their page, and never an attempt at another facility (R4.4, R4.1, R7.4)', function (): void {
    [$donor, $elsewhere] = donorDonatingElsewhere('History');
    $here = donorAttempt($donor, now()->subMonths(6));
    $deferred = DonationAttempt::factory()->create([
        'donor_id' => $donor->id, 'blood_bank_id' => $this->tenant->id, 'status' => DonationAttemptStatus::Deferred,
        'started_at' => now()->subYear(), 'ended_at' => now()->subYear(), 'outcome_notes' => 'Low hemoglobin',
    ]);
    $deferred->timeline()->create([
        'action' => DonationAction::Deferred, 'details' => ['severity' => 'TEMPORARY', 'deferred_until' => now()->subMonths(9)->toDateString()],
        'recorded_by' => $this->staff->bsfStaffAccount->id, 'occured_at' => now()->subYear(),
    ]);

    Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])->assertSeeLivewire(DonationAttemptsRelationManager::class);

    Livewire::test(DonationAttemptsRelationManager::class, ['ownerRecord' => $donor, 'pageClass' => ViewDonor::class])
        ->assertCanSeeTableRecords([$here, $deferred])
        ->assertCanNotSeeTableRecords([$elsewhere]);
});

it('shows a blocked donor\'s attempt history only to the administrators who may lift the block (R2.2)', function (): void {
    [$donor, , $profile] = makeDonor(['last_name' => 'Blockedhistory']);
    donorAttempt($donor, now()->subMonths(6));
    $profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value])->save();
    $offered = fn (): bool => DonationAttemptsRelationManager::canViewForRecord($donor->fresh(), ViewDonor::class);

    expect($offered())->toBeTrue();

    $staff = User::factory()->create(['profile_id' => donorProfile(['last_name' => 'Plainstaff'])->id, 'password' => bcrypt('password'), 'status' => 'VERIFIED']);
    donorStaffAccount($staff, $this->tenant, BsfStaffRole::Staff->value);
    donorLogIn($staff, $this->tenant);

    expect($offered())->toBeFalse();
});
