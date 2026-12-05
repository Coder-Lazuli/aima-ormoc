<?php

namespace Tests\Support;

use App\Actions\AddUnitsToBatchAction;
use App\Actions\ReleaseUnitsFromBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfKind;
use App\Enums\RequestUnitStatus;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BloodServiceFacility;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfUnverified;
use App\Models\BsfVerified;
use App\Models\Donor;
use App\Models\Profile;
use App\Models\User;
use App\Services\PatientDirectory;
use Database\Factories\RegisteredLocation;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Database\Seeders\Support\UnitBatches;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Record factories for the R4.2 blood unit domain tests.
 *
 * These run against the real migrated schema, which RefreshDatabase applies to
 * every Feature test, so every helper here has to satisfy the actual NOT NULL
 * columns, unique constraints and foreign keys. That is why the facility and
 * staff rows go through the project factories and the profile carries a
 * barangay: the columns are mandatory, not optional.
 *
 * @see DonationAttemptTestSupport for the R4.1 attempt fixtures
 */
class BloodUnitFixtures
{
    /**
     * Audit action types and notification types are lookup data the migrations
     * create the table for but do not populate. Call this once per test.
     */
    public static function seedReferenceData(): void
    {
        (new AuditActionTypeSeeder)->run();
        (new NotificationTypeSeeder)->run();
    }

    /**
     * profiles requires a barangay and carries a unique constraint over the
     * whole identity tuple, so repeated calls with the same name still produce
     * distinct rows.
     */
    public static function profile(string $lastName = 'Doe', string $firstName = 'Juan'): Profile
    {
        static $sequence = 0;
        $sequence++;

        return Profile::factory()->create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'middle_name' => '',
            'sex' => 'MALE',
            'birthdate' => now()->subYears(20)->subDays($sequence)->toDateString(),
            'barangay_id' => self::barangay(),
        ]);
    }

    public static function user(Profile $profile): User
    {
        return User::factory()->create([
            'profile_id' => $profile->id,
            'password' => bcrypt('password'),
            'status' => 'VERIFIED',
        ]);
    }

    public static function donor(Profile $profile, string $bloodType = 'O', string $rhFactor = 'POSITIVE'): Donor
    {
        return Donor::factory()->create([
            'profile_id' => $profile->id,
            'blood_type' => $bloodType,
            'rh_factor' => $rhFactor,
        ]);
    }

    public static function facility(string $displayName, BsfKind $kind = BsfKind::BloodBank): BsfVerified
    {
        $factory = BsfVerified::factory();

        return ($kind === BsfKind::BloodStation ? $factory->bloodStation() : $factory->bloodBank())
            ->create(['display_name' => $displayName])
            ->fresh();
    }

    /** An outside source facility, which is any blood_service_facilities row. */
    public static function sourceFacility(string $fullName = 'Partner Station'): BloodServiceFacility
    {
        $creator = self::user(self::profile('Source', 'Owner'));

        return BloodServiceFacility::create([
            'full_name' => $fullName,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ]);
    }

    public static function staff(User $user, BsfVerified $facility, string $role = 'STAFF'): BsfStaffAccount
    {
        return BsfStaffAccount::factory()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'bsf_verified_id' => $facility->getKey(),
            'role' => $role,
            'suspended' => false,
            'created_by' => $user->id,
            'created_at' => now(),
            'updated_by' => $user->id,
            'updated_at' => now(),
        ]);
    }

    /**
     * A blood unit at an arbitrary lifecycle status, so a test can start from
     * wherever the requirement under test begins.
     *
     * `destination_bsf_id` among the overrides is not a column any more (R4.2.10): it puts the unit in a batch for that
     * facility, in the state the unit's status says (in transit with a courier, out of the system closed, else open).
     */
    public static function unit(
        BsfVerified $custodian,
        BsfStaffAccount $staff,
        BloodUnitStatus $status,
        array $overrides = [],
        string $component = 'WHOLE_BLOOD',
    ): BloodUnit {
        $serial = (string) Str::uuid();

        $destination = $overrides['destination_bsf_id'] ?? null;
        unset($overrides['destination_bsf_id']);

        $unit = BloodUnit::create([
            'serial_number' => $serial,
            'type' => 'O',
            'rh_factor' => 'POSITIVE',
            'component' => $component,
            'anticoagulant' => 'CPDA_1',
            'additive_solution' => $component === 'PACKED_RBC' ? 'SAGM' : null,
            'derivation_type' => null,
            // R4.2.2: the collected unit's root points at its own serial.
            'root_id' => $serial,
            'parent_id' => null,
            'max_approx_volume_ml' => 500,
            'current_approx_volume_ml' => 500,
            'min_temp_c' => 2,
            'max_temp_c' => 6,
            'status' => $status,
            'kept_by_verified_bsf' => $custodian->getKey(),
            'source_bsf_id' => $custodian->bsf_id,
            'request_id' => null,
            'request_unit_id' => null,
            'collection' => now()->subDay(),
            'expiration' => now()->addDays(35),
            'added_by' => $staff->getKey(),
            'added_at' => now()->subDay(),
            'updated_by' => $staff->getKey(),
            'updated_at' => now()->subDay(),
            'version' => 1,
            ...$overrides,
        ]);

        if ($destination !== null) {
            self::putInBatch($unit, (int) $destination, $staff);
        }

        return $unit;
    }

    /**
     * R4.2.10: puts a unit in a batch for a facility without an action behind it (a state a test starts from): open, or in
     * transit / closed when the unit's own status is. Stands in for a unit written with a destination before batches.
     */
    public static function putInBatch(BloodUnit $unit, int $destinationBsfId, BsfStaffAccount $staff): BloodBatch
    {
        $status = match ($unit->status) {
            BloodUnitStatus::InTransit => BloodBatchStatus::InTransit,
            BloodUnitStatus::TransferredOutOfSystem => BloodBatchStatus::Closed,
            default => BloodBatchStatus::Open,
        };

        return UnitBatches::place($unit, $destinationBsfId, $status, (string) $staff->getKey(), $unit->request_unit_id !== null ? $unit->request_id : null);
    }

    /** A unit whose donation screening is recorded with every marker non-reactive. */
    public static function screenedUnit(
        BsfVerified $custodian,
        BsfStaffAccount $staff,
        BloodUnitStatus $status = BloodUnitStatus::Stored,
        array $overrides = [],
        string $component = 'WHOLE_BLOOD',
    ): BloodUnit {
        return self::unit($custodian, $staff, $status, [
            'final_screened_at' => now()->subHour(),
            'final_screened_by' => 'Lab',
            'malaria' => false,
            'syphilis_tpha' => false,
            'hbsag' => false,
            'hiv_ag_ab' => false,
            'anti_hcv' => false,
            ...$overrides,
        ], $component);
    }

    public static function request(
        BsfVerified $from,
        BsfStaffAccount $staff,
        string $bloodType = 'O',
        string $rhFactor = 'POSITIVE',
        bool $published = false,
        ?BsfUnverified $forUnverifiedFacility = null,
        ?int $patientId = null,
    ): BloodRequest {
        return BloodRequest::create([
            'id' => (string) Str::uuid(),
            'is_emergency' => false,
            'status' => 'PENDING',
            'patient_name' => 'Requested Patient',
            // R5.6: a request of the facility's own is for a patient on its list, a different one each time unless one is given; a
            // paper request's is only typed.
            'patient_id' => $forUnverifiedFacility !== null ? null : ($patientId ?? self::patient($from, $staff)),
            'physician' => 'Dr. Lorna Reyes',
            'blood_type' => $bloodType,
            'rh_factor' => $rhFactor,
            'published_at' => $published ? now()->subHour() : null,
            'published_by' => $published ? $staff->getKey() : null,
            // Non-null means the request is on behalf of an unverified
            // facility's patient; from_verified_bsf_id is still the administerer.
            'from_unverified_bsf_id' => $forUnverifiedFacility?->getKey(),
            'from_verified_bsf_id' => $from->getKey(),
            'requested_by' => $staff->getKey(),
            'requested_at' => now(),
            'updated_by' => $staff->getKey(),
            'updated_at' => now(),
            'version' => 1,
        ]);
    }

    /** A patient of the facility's list named Requested Patient, with a birthdate of their own so that two are two people. */
    public static function patient(BsfVerified $facility, BsfStaffAccount $staff, string $line = 'Requested Patient'): int
    {
        static $days = 0;

        return (int) app(PatientDirectory::class)
            ->fromLine($facility->getKey(), $line, $staff, 'MALE', Carbon::create(1950, 1, 1)->addDays(++$days)->toDateString())
            ->getKey();
    }

    /**
     * A recorded but unverified facility: a `blood_service_facilities` row with
     * a `bsf_unverified` placeholder and no `bsf_verified` counterpart at all.
     * That last part is the whole point - it is why a unit destined for one of
     * these cannot be reserved by a facility batch of the verified network, which takes a
     * BsfVerified.
     */
    public static function unverifiedFacility(string $displayName = 'Outreach Station'): BsfUnverified
    {
        $facility = self::sourceFacility($displayName);

        return BsfUnverified::create([
            'bsf_id' => $facility->getKey(),
            'display_name' => $displayName,
            'created_by' => $facility->created_by,
            'created_at' => now(),
        ]);
    }

    public static function requestUnit(
        BloodRequest $request,
        string $component = 'WHOLE_BLOOD',
        string $status = RequestUnitStatus::Pending->value,
    ): BloodRequestUnit {
        return BloodRequestUnit::create([
            'blood_request_id' => $request->getKey(),
            'component' => $component,
            'status' => $status,
            'handling_bsf_verified_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
            'version' => 1,
        ]);
    }

    /**
     * R4.2.10: sets a unit aside for a facility the way Create batch does, in a batch (a new one, or `$into`). Stands in for
     * the unit-level reserve this replaced. A refusal is a ValidationException, as the scan's own check is.
     *
     * @param  BsfVerified|BloodServiceFacility|int  $destination  a facility, or its `blood_service_facilities` id
     */
    public static function setAside(BloodUnit $unit, BsfVerified|BloodServiceFacility|int $destination, BsfStaffAccount $actor, ?int $baseVersion = null, ?string $notes = null, ?BloodBatch $into = null): BloodUnit
    {
        $bsfId = match (true) {
            $destination instanceof BsfVerified => (int) $destination->bsf_id,
            $destination instanceof BloodServiceFacility => (int) $destination->getKey(),
            default => $destination,
        };

        app(AddUnitsToBatchAction::class)->handle($actor, $bsfId, [(string) $unit->getKey()], $into, $notes);

        return $unit->refresh();
    }

    /** R4.2.10: takes a unit out of its batch with a reason, as releasing it from the batch's page does. */
    public static function clearReservation(BloodUnit $unit, BsfStaffAccount $actor, ?int $baseVersion = null, ?string $notes = null): BloodUnit
    {
        $batch = $unit->refresh()->batch;

        if ($batch === null) {
            throw ValidationException::withMessages(['units' => 'This unit is in no batch.']);
        }

        app(ReleaseUnitsFromBatchAction::class)->handle($batch, [(string) $unit->getKey()], $actor, (string) $notes);

        return $unit->refresh();
    }

    private static function barangay(): int
    {
        return RegisteredLocation::barangayId();
    }
}
