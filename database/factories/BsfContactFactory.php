<?php

namespace Database\Factories;

use App\Enums\ContactKind;
use App\Models\BsfContact;
use App\Models\BsfVerified;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BsfContact>
 */
class BsfContactFactory extends Factory
{
    protected $model = BsfContact::class;

    public function definition(): array
    {
        return [
            'bsf_verified_id' => BsfVerified::factory(),
            'contact' => fake()->unique()->safeEmail(),
            'kind' => ContactKind::Email,
            'verified_at' => now(),
            'created_at' => now(),
        ];
    }

    public function phoneNumber(): static
    {
        return $this->state(fn (): array => [
            'contact' => fake()->unique()->numerify('09#########'),
            'kind' => ContactKind::PhoneNumber,
        ]);
    }
}
