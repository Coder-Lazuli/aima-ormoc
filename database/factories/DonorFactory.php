<?php

namespace Database\Factories;

use App\Models\Donor;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Donor>
 */
class DonorFactory extends Factory
{
    protected $model = Donor::class;

    public function definition(): array
    {
        return [
            'blood_type' => null,
            'rh_factor' => null,
            'deferral_status' => null,
            'deferred_until' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Donor $donor): void {
            // ??= so a caller that passes its own profile_id keeps it.
            $donor->profile_id ??= Profile::factory()->create()->id;
        });
    }
}
