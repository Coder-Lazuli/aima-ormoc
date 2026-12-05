<?php

namespace Database\Factories;

use App\Enums\DonationAttemptStatus;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\Donor;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DonationAttempt>
 */
class DonationAttemptFactory extends Factory
{
    protected $model = DonationAttempt::class;

    public function definition(): array
    {
        return [
            'status' => DonationAttemptStatus::WaitingInterview,
            'started_at' => now(),
            'created_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (DonationAttempt $attempt): void {
            // ??= so a caller that passes its own donor_id, blood_bank_id or
            // actor ids keeps them. Nothing in the schema forces a donor or a
            // bank into existence, so when the caller supplies those ids the
            // factory creates neither - a stray Donor row would otherwise turn
            // up in unrelated table-count assertions.
            $attempt->donor_id ??= Donor::factory()->create()->id;
            $attempt->blood_bank_id ??= BsfVerified::factory()->create()->id;

            // The staff account is minted against the attempt's own bank. It
            // used to be built from an independent BsfVerified, which left the
            // actor belonging to a different facility than the attempt.
            $attempt->created_by ??= BsfStaffAccount::factory()
                ->create(['bsf_verified_id' => $attempt->blood_bank_id])->id;
            $attempt->updated_by ??= $attempt->created_by;
        });
    }
}
