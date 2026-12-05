<?php

namespace Database\Factories;

use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BsfStaffAccount>
 */
class BsfStaffAccountFactory extends Factory
{
    protected $model = BsfStaffAccount::class;

    public function definition(): array
    {
        return [
            'id' => (string) Str::uuid(),
            'role' => 'STAFF',
            'suspended' => false,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (BsfStaffAccount $staff): void {
            // ??= so a caller that supplies its own user or facility keeps it.
            // The real migration makes user_id, bsf_verified_id, created_by and
            // updated_by NOT NULL with foreign keys, so the factory only fills
            // the gaps. No user is minted when the caller already passed one.
            $user = $staff->user_id === null ? User::factory()->create() : null;

            $staff->user_id ??= $user->id;
            $staff->bsf_verified_id ??= BsfVerified::factory()->create()->id;
            $staff->created_by ??= $staff->user_id;
            $staff->updated_by ??= $staff->user_id;
        });
    }

    public function administrator(): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => 'ADMINISTRATOR',
        ]);
    }
}
