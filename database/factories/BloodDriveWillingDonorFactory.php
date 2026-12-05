<?php

namespace Database\Factories;

use App\Models\BloodDrive;
use App\Models\BloodDriveWillingDonor;
use App\Models\DonorAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BloodDriveWillingDonor>
 */
class BloodDriveWillingDonorFactory extends Factory
{
    protected $model = BloodDriveWillingDonor::class;

    public function definition(): array
    {
        return [
            'marked_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (BloodDriveWillingDonor $row): void {
            $row->blood_drive_id ??= BloodDrive::factory()->create()->getKey();
            $row->donor_acc_id ??= DonorAccount::factory()->create()->getKey();
        });
    }

    /**
     * R5.3-EX16's excluded state: a deactivated or suspended account's vote is
     * excluded from the count and the audience, never deleted.
     */
    public function deactivated(): static
    {
        return $this->state(fn (array $attributes) => [
            'donor_acc_id' => DonorAccount::factory()->deactivated()->create()->getKey(),
        ]);
    }
}
