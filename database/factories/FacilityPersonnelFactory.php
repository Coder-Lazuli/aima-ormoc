<?php

namespace Database\Factories;

use App\Enums\PersonnelKind;
use App\Models\BsfStaffAccount;
use App\Models\FacilityPersonnel;
use App\Support\PersonName;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FacilityPersonnel>
 */
class FacilityPersonnelFactory extends Factory
{
    protected $model = FacilityPersonnel::class;

    public function definition(): array
    {
        return [
            'last_name' => fake()->lastName(),
            'first_name' => fake()->firstName(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (FacilityPersonnel $person): void {
            // Whoever recorded them belongs to the facility, so a caller that names only the
            // recorder gets that recorder's facility.
            if ($person->created_by === null) {
                $person->created_by = BsfStaffAccount::factory()->create([
                    'bsf_verified_id' => $person->bsf_verified_id,
                ])->id;
            }

            $person->bsf_verified_id ??= BsfStaffAccount::query()->find($person->created_by)?->bsf_verified_id;
        });
    }

    /** A person written as one line, "Carlo dela Cruz": the first word is the first name, the last word the last name. */
    public function named(string $line): static
    {
        return $this->state(fn (): array => PersonName::fromLine($line));
    }

    public function physician(): static
    {
        return $this->state(fn (): array => ['kind' => PersonnelKind::Physician->value]);
    }

    public function blocked(): static
    {
        return $this->state(fn (): array => ['blocked_at' => now()]);
    }
}
