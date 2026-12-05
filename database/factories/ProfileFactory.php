<?php

namespace Database\Factories;

use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Profile>
 */
class ProfileFactory extends Factory
{
    protected $model = Profile::class;

    public function definition(): array
    {
        return [
            'first_name' => fake()->unique()->firstName(),
            'last_name' => fake()->unique()->lastName(),
            'middle_name' => '',
            'suffix' => null,
            'sex' => fake()->randomElement(['MALE', 'FEMALE']),
            'birthdate' => fake()->date(),
            'block_status' => 'ACTIVE',
            'block_requested_at' => null,
            'blocked_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Profile $profile): void {
            // ??= so a caller that passes its own barangay_id keeps it.
            $profile->barangay_id ??= RegisteredLocation::barangayId();
        });
    }

    public function blocked(): static
    {
        return $this->state(fn (array $attributes) => [
            'block_status' => 'BLOCKED',
            'block_requested_at' => now(),
        ]);
    }
}
