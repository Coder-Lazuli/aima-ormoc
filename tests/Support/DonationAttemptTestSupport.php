<?php

namespace Tests\Support;

use App\Enums\BsfKind;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Donor;
use App\Models\Profile;
use App\Models\User;
use Database\Factories\RegisteredLocation;
use Illuminate\Support\Str;

/**
 * Record factories for the R4.1 donation attempt and R4.2 blood unit
 * domain tests.
 *
 * The tables come from the real migrations, which RefreshDatabase runs for
 * every Feature test, so a helper here has to satisfy the actual NOT NULL
 * columns, unique constraints and foreign keys rather than a permissive local
 * copy of the schema.
 */
class DonationAttemptTestSupport
{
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

    private static function barangay(): int
    {
        return RegisteredLocation::barangayId();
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

    public static function request(
        BsfVerified $from,
        BsfStaffAccount $staff,
        string $bloodType = 'O',
        string $rhFactor = 'POSITIVE',
        bool $published = false,
    ): BloodRequest {
        return BloodRequest::create([
            'id' => (string) Str::uuid(),
            'is_emergency' => false,
            'status' => 'PENDING',
            'patient_name' => 'Requested Patient',
            'physician' => 'Dr. Lorna Reyes',
            'blood_type' => $bloodType,
            'rh_factor' => $rhFactor,
            'published_at' => $published ? now()->subHour() : null,
            'published_by' => $published ? $staff->getKey() : null,
            'from_verified_bsf_id' => $from->getKey(),
            'from_unverified_bsf_id' => null,
            'requested_by' => $staff->getKey(),
            'requested_at' => now(),
            'updated_by' => $staff->getKey(),
            'updated_at' => now(),
            'version' => 1,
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
}
