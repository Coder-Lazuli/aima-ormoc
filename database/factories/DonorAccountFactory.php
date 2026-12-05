<?php

namespace Database\Factories;

use App\Models\DonorAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<DonorAccount>
 */
class DonorAccountFactory extends Factory
{
    protected $model = DonorAccount::class;

    public function definition(): array
    {
        return [
            'id' => (string) Str::uuid(),
            'active_status' => 'ACTIVE',
            'created_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (DonorAccount $donorAccount): void {
            // ??= so a caller that passes its own user_id or actor ids keeps
            // them. The real migration makes all three NOT NULL foreign keys.
            $user = $donorAccount->user_id === null ? User::factory()->create() : null;

            $donorAccount->user_id ??= $user->id;
            $donorAccount->created_by ??= $donorAccount->user_id;
            $donorAccount->updated_by ??= $donorAccount->user_id;
        });
    }

    /**
     * R2.1: a donor who has stepped away. Also the state R5.3-EX16 excludes from
     * a drive's willing count and notification audience.
     */
    public function deactivated(): static
    {
        return $this->state(fn (array $attributes) => [
            'active_status' => 'DEACTIVATED',
        ]);
    }

    public function suspended(): static
    {
        return $this->state(fn (array $attributes) => [
            'active_status' => 'SUSPENDED',
        ]);
    }
}
