<?php

namespace Database\Factories;

use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BloodUnit>
 */
class BloodUnitFactory extends Factory
{
    protected $model = BloodUnit::class;

    public function definition(): array
    {
        $serial = (string) Str::uuid();

        return [
            'serial_number' => $serial,
            'type' => fake()->randomElement(['A', 'B', 'AB', 'O']),
            'rh_factor' => fake()->randomElement(['POSITIVE', 'NEGATIVE']),
            'component' => 'WHOLE_BLOOD',
            'anticoagulant' => fake()->randomElement(['CPDA_1', 'CPD', 'ACD']),
            'root_id' => $serial,
            'parent_id' => null,
            'derivation_type' => null,
            'max_approx_volume_ml' => 450,
            'current_approx_volume_ml' => 450,
            'min_temp_c' => 1,
            'max_temp_c' => 6,
            'status' => BloodUnitStatus::Processing,
            'collection' => now(),
            'expiration' => now()->addDays(35),
            'added_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (BloodUnit $unit): void {
            // ??= so a caller that passes its own kept_by_verified_bsf,
            // source_bsf_id or actor ids keeps them; the facility is only
            // created when the caller did not name one.
            $verified = $unit->kept_by_verified_bsf === null
                ? BsfVerified::factory()->create()
                : null;

            $unit->kept_by_verified_bsf ??= $verified->id;
            $unit->source_bsf_id ??= $verified->bsf_id;

            // Minted against the unit's own facility rather than an unrelated
            // one, so the actor belongs to the bank that holds the unit.
            $unit->added_by ??= BsfStaffAccount::factory()
                ->create(['bsf_verified_id' => $unit->kept_by_verified_bsf])->id;
            $unit->updated_by ??= $unit->added_by;
        });
    }
}
