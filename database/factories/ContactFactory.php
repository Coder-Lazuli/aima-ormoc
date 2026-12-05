<?php

namespace Database\Factories;

use App\Models\Contact;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contact>
 */
class ContactFactory extends Factory
{
    protected $model = Contact::class;

    public function definition(): array
    {
        return [
            'contact' => fake()->unique()->safeEmail(),
            'kind' => 'EMAIL',
            'claim_otp' => null,
            'claim_otp_expiry' => null,
            'claiming_user_id' => null,
            'user_claimed_at' => null,
            'verified_at' => null,
            'created_at' => now(),
        ];
    }

    public function phoneNumber(): static
    {
        return $this->state(fn (array $attributes) => [
            'contact' => fake()->unique()->numerify('09#########'),
            'kind' => 'PHONE_NUMBER',
        ]);
    }

    public function claimedBy(int $userId): static
    {
        return $this->state(fn (array $attributes) => [
            'claiming_user_id' => $userId,
            'user_claimed_at' => now(),
            'verified_at' => now(),
        ]);
    }
}
