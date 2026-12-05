<?php

namespace Database\Factories;

use App\Models\BloodServiceFacility;
use App\Models\BsfVerified;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BsfVerified>
 */
class BsfVerifiedFactory extends Factory
{
    protected $model = BsfVerified::class;

    public function definition(): array
    {
        return [
            'kind' => fake()->randomElement(['BLOOD_BANK', 'BLOOD_STATION']),
            'status' => 'ACTIVE',
            // Fixtures are past the first-login scarcity setup unless a test asks.
            'scarcity_configured' => true,
            'display_name' => fake()->unique()->company(),
            'latitude' => 11.0042,
            'longitude' => 124.6113,
            'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
            'work_days_and_hrs' => [],
            'donation_days_and_hrs' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (BsfVerified $verified): void {
            // bsf_verified.created_by is a UUID FK to app_admin_accounts and
            // updated_by is an int FK to users, so this genuinely needs a user
            // who is an app admin - hence the explicit withAppAdmin().
            //
            // status VERIFIED and a verified_at stamp, because UserFactory's
            // default is UNVERIFIED with no contact - which is exactly what
            // User::revoked() selects on. Leaving it UNVERIFIED made every
            // facility this factory built silently add a revoked user to the
            // database, so any test counting revoked users had to subtract an
            // invisible fixture cost. This account exists because the schema
            // demands a creator, not because it is a revoked donor.
            $admin = User::factory()->withAppAdmin()->create([
                'status' => 'VERIFIED',
                'verified_at' => now(),
            ]);

            // ??= so a caller that passes its own bsf_id, created_by,
            // updated_by or barangay_id keeps it. The real migrations make all
            // four NOT NULL with foreign keys, so the factory only fills the
            // gaps rather than overwriting a deliberate fixture value.
            $verified->bsf_id ??= $this->createFacility($verified->display_name, $admin->id);
            $verified->created_by ??= $admin->appAdminAccount->id;
            $verified->updated_by ??= $admin->id;
            $verified->barangay_id ??= RegisteredLocation::barangayId();
        });
    }

    public function bloodBank(): static
    {
        return $this->state(fn (array $attributes) => [
            'kind' => 'BLOOD_BANK',
        ]);
    }

    /** A facility whose administrator has not completed the first-login scarcity setup. */
    public function unconfigured(): static
    {
        return $this->state(fn (array $attributes) => [
            'scarcity_configured' => false,
        ]);
    }

    public function suspended(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'SUSPENDED',
            'version' => 2,
        ]);
    }

    public function decommissioned(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'DECOMMISSIONED',
            'version' => 2,
        ]);
    }

    public function bloodStation(): static
    {
        return $this->state(fn (array $attributes) => [
            'kind' => 'BLOOD_STATION',
        ]);
    }

    private function createFacility(string $fullName, int $userId): int
    {
        return BloodServiceFacility::create([
            'full_name' => $fullName,
            'display_name' => $fullName,
            'created_by' => $userId,
            'updated_by' => $userId,
        ])->id;
    }
}
