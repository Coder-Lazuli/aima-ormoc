<?php

namespace Database\Factories;

use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use App\Models\BsfVerified;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BloodDriveBsfPartner>
 */
class BloodDriveBsfPartnerFactory extends Factory
{
    protected $model = BloodDriveBsfPartner::class;

    public function definition(): array
    {
        return [
            'invited_at' => now(),
            // Invited but not yet answered, which is the state a partner sits in
            // between the host's invite (EX2) and its own admin's accept (EX3).
            'accepted_at' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (BloodDriveBsfPartner $partner): void {
            $partner->blood_drive_id ??= BloodDrive::factory()->create()->getKey();
            $partner->partner_bsf_id ??= BsfVerified::factory()->bloodBank()->create()->getKey();
        });
    }

    public function accepted(): static
    {
        return $this->state(fn (array $attributes) => [
            'accepted_at' => now(),
        ]);
    }

    public function partner(BsfVerified $bsf): static
    {
        return $this->state(fn (array $attributes) => [
            'partner_bsf_id' => $bsf->getKey(),
        ]);
    }
}
